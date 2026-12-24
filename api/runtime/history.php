<?php
declare(strict_types=1);

function dc_cockpit_cache_dir(): string {
    return __DIR__ . '/../../data/cache';
}

function dc_history_path(): string { return dc_cockpit_cache_dir() . '/gateway_history.json'; }
function dc_state_cache_path(): string { return dc_cockpit_cache_dir() . '/runtime_state.json'; }

function dc_cache_ensure_dir(): void {
    $dir = dc_cockpit_cache_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
}

function dc_cache_write_json(string $path, array $payload, int $maxBytes = 262144): void {
    dc_cache_ensure_dir();

    $json = json_encode($payload, JSON_PRETTY_PRINT);
    if (!is_string($json)) return;

    if ($maxBytes > 0 && strlen($json) > $maxBytes) {
        return;
    }

    $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        return;
    }

    @chmod($tmp, 0644);
    @rename($tmp, $path);
}

function dc_load_history(): array {
    $file = dc_history_path();
    if (!is_readable($file)) return ['signature' => '', 'rows' => []];
    $json = json_decode((string)@file_get_contents($file), true);
    if (!is_array($json)) return ['signature' => '', 'rows' => []];
    if (!isset($json['rows']) || !is_array($json['rows'])) $json['rows'] = [];
    if (!isset($json['signature'])) $json['signature'] = '';
    return $json;
}
function dc_save_history(array $payload): void {
    if (!isset($payload['rows']) || !is_array($payload['rows'])) {
        $payload['rows'] = [];
    }

    usort($payload['rows'], fn($a, $b) => strcmp((string)($b['utc'] ?? ''), (string)($a['utc'] ?? '')));
    $payload['rows'] = array_slice($payload['rows'], 0, 240);

    // Keep history bounded by both row count and file size. If unusually long
    // rows would exceed the byte cap, shrink further rather than leaving stale
    // or ever-growing history behind.
    while (count($payload['rows']) > 20) {
        $json = json_encode($payload, JSON_PRETTY_PRINT);
        if (is_string($json) && strlen($json) <= 262144) {
            break;
        }
        $payload['rows'] = array_slice($payload['rows'], 0, max(20, count($payload['rows']) - 20));
    }

    dc_cache_write_json(dc_history_path(), $payload, 262144);
}
function dc_merge_value_is_useful($value): bool {
    $value = trim((string)$value);
    return $value !== '' && $value !== '--' && $value !== '-';
}

function dc_merge_prefer_useful_row(array $preferred, array $fallback): array {
    // Keep the newest/current row shape, but do not lose useful duration,
    // quality, or lookup fields when another adapter pass returns the same
    // row with blanks. This prevents mode switches from turning Dur(s) back
    // into -- for already-known activity rows.
    foreach (['dur', 'loss', 'ber', 'callsign_display', 'dmr_id', 'qrz_url', 'callsign_lookup'] as $field) {
        if ((!dc_merge_value_is_useful($preferred[$field] ?? '') && dc_merge_value_is_useful($fallback[$field] ?? ''))
            || ($field === 'dur' && !is_numeric($preferred[$field] ?? '') && is_numeric($fallback[$field] ?? ''))) {
            $preferred[$field] = $fallback[$field];
        }
    }
    return $preferred;
}

// Native playback is generated locally, not received from a network. Older
// Cockpit versions persisted P25/NXDN playback with the outgoing LNet label.
function dc_history_normalize_direction(array $row): array {
    if (!empty($row['p25_local_echo']) || !empty($row['nxdn_local_echo'])) {
        $row['src'] = 'Local';
    }
    return $row;
}

function dc_history_row_is_local(array $row): bool {
    return in_array(strtoupper((string)($row['src'] ?? '')), ['LNET', 'RF', 'LOCAL'], true);
}

// The old BM/IPSC3/M17 parsers could attach the current connection target to
// every event in a retained log. Only reconcile a cached variant when a
// unique authoritative event is present in the current parser output. Never
// collapse rows merely because they belong to the same Parrot session.
function dc_history_native_reconcile_key(array $row): ?string {
    $confidence = (string)($row['identity_confidence'] ?? '');
    $mode = (string)($row['mode'] ?? '');
    $prefixes = ['DMR/BM'=>'bmtd_', 'DMR/IPSC3'=>'ipsc3d_', 'M17'=>'m17d_'];
    if (!isset($prefixes[$mode]) || !str_starts_with($confidence, $prefixes[$mode])) return null;
    $utc = (string)($row['utc'] ?? '');
    $station = (string)($row['m17_source_raw'] ?? $row['callsign'] ?? '');
    $direction = (string)($row['src'] ?? '');
    if ($utc === '' || $station === '' || $station === '--' || $direction === '') return null;
    return json_encode([$mode, $utc, $station, $direction], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function dc_history_exact_key(array $row): string {
    return json_encode([
        (string)($row['utc'] ?? ''), (string)($row['mode'] ?? ''),
        (string)($row['m17_source_raw'] ?? $row['callsign'] ?? ''), (string)($row['target'] ?? ''),
        (string)($row['src'] ?? ''), (string)($row['ipsc3_slot'] ?? ''),
        (string)($row['ipsc3_server'] ?? ''),
        (string)($row['m17_endpoint'] ?? ''),
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function dc_history_m17_named_target(string $target): bool {
    return preg_match('/^(?:(?:M17-[A-Z0-9-]+|URF[A-Z0-9]{3}|VEX[A-Z0-9]{2,5}) [A-Z]|M17-M17#)$/D', $target) === 1;
}

function dc_merge_history(array $existing, array $current): array {
    $map = [];
    $authoritative = [];
    foreach ($current as $row) {
        $row = dc_history_normalize_direction($row);
        $key = dc_history_exact_key($row);
        $map[$key] = isset($map[$key]) ? dc_merge_prefer_useful_row($map[$key], $row) : $row;
        $native = dc_history_native_reconcile_key($row);
        if ($native !== null) $authoritative[$native][$key] = true;
    }
    foreach ($existing as $row) {
        $row = dc_history_normalize_direction($row);
        // A cached D-Star live indication is not evidence that the radio is
        // still receiving. Only the current native observation can supply RX.
        if (($row['mode'] ?? '') === 'D-Star' && ($row['dur'] ?? '') === 'RX') {
            $row['dur'] = '--';
        }
        $key = dc_history_exact_key($row);
        $native = dc_history_native_reconcile_key($row);
        if ($native !== null && isset($authoritative[$native]) && count($authoritative[$native]) === 1) {
            $candidate = array_key_first($authoritative[$native]);
            $new = $map[$candidate];
            // Do not conflate separate slots or servers when those are known.
            $compatible = true;
            foreach (['ipsc3_slot', 'ipsc3_server', 'm17_endpoint'] as $field) {
                if (!empty($row[$field]) && !empty($new[$field]) && $row[$field] !== $new[$field]) $compatible = false;
            }
            if ($compatible) {
                // A previously verified M17 display name stays with its logged
                // endpoint when the state file no longer supplies a name.
                if (($new['mode'] ?? '') === 'M17' && !empty($new['m17_endpoint'])
                    && ($row['m17_endpoint'] ?? '') === $new['m17_endpoint']
                    && dc_history_m17_named_target((string)($row['target'] ?? ''))
                    && !dc_history_m17_named_target((string)($new['target'] ?? ''))) {
                    $map[$candidate]['target'] = $row['target'];
                }
                $key = $candidate;
            }
        }
        $map[$key] = isset($map[$key]) ? dc_merge_prefer_useful_row($map[$key], $row) : $row;
    }
    $rows = array_values($map);
    usort($rows, fn($a,$b) => strcmp((string)($b['utc'] ?? ''), (string)($a['utc'] ?? '')));
    // Busy RX traffic must not evict the most recent local transmissions
    // before the separate Local Activity table can display them. Preserve a
    // small reserve in each direction, then fill the same bounded history.
    $selected = [];
    $local = 0; $network = 0;
    foreach ($rows as $i => $row) {
        if (dc_history_row_is_local($row)) {
            if ($local++ < 24) $selected[$i] = true;
        } elseif (strtoupper((string)($row['src'] ?? '')) === 'NET') {
            if ($network++ < 24) $selected[$i] = true;
        }
    }
    foreach ($rows as $i => $row) {
        if (count($selected) >= 120) break;
        $selected[$i] = true;
    }
    ksort($selected);
    return array_values(array_intersect_key($rows, $selected));
}
function dc_history_duplicate_key(array $row): string {
    $station = (string)($row['callsign_display'] ?? ($row['callsign'] ?? ''));
    return implode('|', [
        (string)($row['utc'] ?? ''),
        trim($station),
        (string)($row['target'] ?? ''),
        (string)($row['src'] ?? ''),
    ]);
}

function dc_history_row_epoch(array $row): int {
    $utc = trim((string)($row['utc'] ?? ''));
    if ($utc === '') return 0;

    try {
        return (new DateTime($utc, new DateTimeZone('UTC')))->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

function dc_history_station_target_key(array $row): string {
    $station = strtoupper(trim((string)($row['callsign_display'] ?? $row['callsign'] ?? '')));
    $target = trim((string)($row['target'] ?? ''));
    $src = strtoupper(trim((string)($row['src'] ?? '')));

    return $station . '|' . $target . '|' . $src;
}

function dc_history_remove_cross_mode_duplicates(array $rows): array {
    $digitalKeys = [];
    $tgifNearby = [];

    foreach ($rows as $row) {
        $mode = (string)($row['mode'] ?? '');
        if ($mode === 'NXDN' || $mode === 'P25' || $mode === 'DMR/TGIF') {
            $digitalKeys[dc_history_duplicate_key($row)] = true;
        }

        if ($mode === 'DMR/TGIF') {
            $key = dc_history_station_target_key($row);
            if ($key !== '||') {
                $tgifNearby[$key][] = dc_history_row_epoch($row);
            }
        }
    }

    if (!$digitalKeys && !$tgifNearby) {
        return $rows;
    }

    $out = [];
    foreach ($rows as $row) {
        $mode = (string)($row['mode'] ?? '');
        if ($mode === 'DMR/BM' && !str_starts_with((string)($row['identity_confidence'] ?? ''), 'bmtd_') && isset($digitalKeys[dc_history_duplicate_key($row)])) {
            continue;
        }

        // TGIFD traffic can appear briefly as stock DMR/BM after mode handoff
        // because Analog_Bridge is still in DMR mode. If a BM row has the same
        // station/target/source as a nearby real DMR/TGIF row, drop the fake BM
        // copy while preserving real BM rows such as the current BM talkgroup.
        if ($mode === 'DMR/BM' && !str_starts_with((string)($row['identity_confidence'] ?? ''), 'bmtd_')) {
            $key = dc_history_station_target_key($row);
            $epoch = dc_history_row_epoch($row);

            if ($epoch > 0 && isset($tgifNearby[$key])) {
                foreach ($tgifNearby[$key] as $tgifEpoch) {
                    if ($tgifEpoch > 0 && abs($epoch - $tgifEpoch) <= 180) {
                        continue 2;
                    }
                }
            }
        }

        $out[] = $row;
    }

    return $out;
}

function dc_history_target_digits(string $target): string {
    return preg_replace('/\D+/', '', $target) ?? '';
}

function dc_history_display_station(array $row): string {
    return trim((string)($row['callsign_display'] ?? $row['callsign'] ?? ''));
}

function dc_history_parrot_display_key(array $row): string {
    $mode = strtoupper((string)($row['mode'] ?? ''));
    $src = strtoupper((string)($row['src'] ?? ''));
    $target = (string)($row['target'] ?? '');
    $targetDigits = dc_history_target_digits($target);

    // P25/NXDN talkback/parrot rows can appear multiple ways in history:
    // PARROT, 10999, 9999, or the local callsign. Display one stock-style row.
    if ($src === 'NET' && ($mode === 'P25' || $mode === 'NXDN') && $targetDigits === '10') {
        return implode('|', [
            (string)($row['utc'] ?? ''),
            $mode,
            'PARROT_TG10',
            $target,
            $src,
            (string)($row['dur'] ?? ''),
        ]);
    }

    // P25 TG 9999 is commonly shown by stock DVSwitch as MMDVM.
    if ($src === 'NET' && $mode === 'P25' && $targetDigits === '9999') {
        return implode('|', [
            (string)($row['utc'] ?? ''),
            $mode,
            'MMDVM_TG9999',
            $target,
            $src,
            (string)($row['dur'] ?? ''),
        ]);
    }

    return implode('|', [
        (string)($row['utc'] ?? ''),
        $mode,
        dc_history_native_reconcile_key($row) !== null ? (string)($row['callsign'] ?? '') : dc_history_display_station($row),
        $target,
        $src,
        (string)($row['dur'] ?? ''),
        (string)($row['ipsc3_slot'] ?? ''),
        (string)($row['ipsc3_server'] ?? ''),
        (string)($row['m17_endpoint'] ?? ''),
    ]);
}

function dc_history_display_row_score(array $row): int {
    $mode = strtoupper((string)($row['mode'] ?? ''));
    $src = strtoupper((string)($row['src'] ?? ''));
    $targetDigits = dc_history_target_digits((string)($row['target'] ?? ''));
    $station = strtoupper(dc_history_display_station($row));

    $score = 0;

    if ($src === 'LNET') {
        $score += 20;
    }

    if ($src === 'NET' && ($mode === 'P25' || $mode === 'NXDN') && $targetDigits === '10') {
        if ($station === 'PARROT') {
            $score += 100;
        } elseif (preg_match('/^\d+$/', $station)) {
            $score += 10;
        }
    }

    if ($src === 'NET' && $mode === 'P25' && $targetDigits === '9999') {
        if ($station === 'MMDVM') {
            $score += 100;
        } elseif (preg_match('/^\d+$/', $station)) {
            $score += 10;
        }
    }

    if (dc_merge_value_is_useful($row['dur'] ?? '')) {
        $score += 5;
    }
    if (dc_merge_value_is_useful($row['loss'] ?? '') || dc_merge_value_is_useful($row['ber'] ?? '')) {
        $score += 3;
    }

    return $score;
}

function dc_history_display_rows(array $rows, int $limit = 16): array {
    $rows = dc_history_remove_cross_mode_duplicates($rows);

    $deduped = [];
    foreach ($rows as $row) {
        $key = dc_history_parrot_display_key($row);

        if (!isset($deduped[$key])) {
            $deduped[$key] = $row;
            continue;
        }

        $old = $deduped[$key];

        if (dc_history_display_row_score($row) > dc_history_display_row_score($old)) {
            $deduped[$key] = dc_merge_prefer_useful_row($row, $old);
        } else {
            $deduped[$key] = dc_merge_prefer_useful_row($old, $row);
        }
    }

    $deduped = array_values($deduped);
    usort($deduped, fn($a, $b) => strcmp((string)($b['utc'] ?? ''), (string)($a['utc'] ?? '')));

    return array_slice($deduped, 0, $limit);
}

function dc_load_state_cache(): array {
    $f = dc_state_cache_path();
    if (!is_readable($f)) return [];
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : [];
}
function dc_save_state_cache(array $state): void {
    dc_cache_write_json(dc_state_cache_path(), $state, 65536);
}
?>
