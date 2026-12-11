<?php
declare(strict_types=1);

// Optional additional local application root, configured by root outside the
// distributable application. No development paths or web-supplied roots.
function dc_nxdnd_trusted_file(string $path): bool {
    clearstatcache(true, $path);
    $s = @lstat($path);
    return is_array($s) && ($s['mode'] & 0170000) === 0100000 &&
        $s['uid'] === 0 && $s['nlink'] === 1 && ($s['mode'] & 0022) === 0;
}
function dc_nxdnd_roots(): array {
    $roots = ['/var/www/html/alltune2'];
    $file = '/etc/dvswitch-cockpit/alltune2-observer-root';
    if (dc_nxdnd_trusted_file($file)) {
        $root = trim((string)@file_get_contents($file, false, null, 0, 4096));
        if (preg_match('~^/[A-Za-z0-9_./-]+$~D', $root) && realpath($root) === $root && is_dir($root)) $roots[] = $root;
    }
    return array_values(array_unique($roots));
}
function dc_nxdnd_id(string $value): bool {
    return preg_match('/^[1-9][0-9]{0,7}$/D', $value) === 1 && (int)$value <= 65535;
}
function dc_nxdnd_observation(string $root, string $proc = '/proc'): array {
    $path = $root . '/run/alltune2-nxdnd.state';
    if (!dc_nxdnd_trusted_file($path) || @filesize($path) > 4096) return [];
    $state = @parse_ini_file($path, false, INI_SCANNER_RAW);
    if (!is_array($state) || ($state['format'] ?? '') !== 'alltune2-observation-v1' || ($state['active'] ?? '') !== 'true') return [];
    $pid = (string)($state['pid'] ?? ''); $target = (string)($state['target'] ?? '');
    $ticks = (string)($state['start_ticks'] ?? ''); $mode = (string)($state['mode'] ?? '');
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $pid) || !preg_match('/^[1-9][0-9]{0,19}$/D', $ticks) || !dc_nxdnd_id($target) ||
        !in_array($mode, ['reflector','local_parrot'], true) || ($mode === 'local_parrot' && $target !== '10')) return [];
    $cmd = explode("\0", (string)@file_get_contents($proc . '/' . $pid . '/cmdline'));
    if (!in_array($cmd[0] ?? '', [$root.'/nxdnd/bin/nxdnd-arm64', $root.'/nxdnd/bin/nxdnd-amd64'], true) || ($cmd[1] ?? '') !== '--config' ||
        ($cmd[2] ?? '') !== $root.'/run/nxdnd-effective.ini') return [];
    $stat = (string)@file_get_contents($proc . '/' . $pid . '/stat');
    $end = strrpos($stat, ')');
    if ($end === false) return [];
    $fields = preg_split('/\s+/', trim(substr($stat, $end + 1)));
    // /proc/PID/stat field 22, after the executable's parenthesized name.
    if (($fields[19] ?? '') !== $ticks || in_array($fields[0] ?? '', ['Z','X','x'], true)) return [];
    return ['pid'=>$pid,'target'=>$target,'mode'=>$mode,'root'=>$root];
}
function dc_nxdnd_active_observation(?array $roots = null, string $proc = '/proc'): array {
    $found = [];
    foreach ($roots ?? dc_nxdnd_roots() as $root) {
        $s = dc_nxdnd_observation($root, $proc);
        if ($s) $found[] = $s;
    }
    // Never guess which of two simultaneous owners is authoritative.
    return count($found) === 1 ? $found[0] : [];
}
function dc_nxdnd_tail(string $path): array {
    if (!dc_nxdnd_trusted_file($path)) return [];
    $f = @fopen($path, 'rb');
    if (!$f) return [];
    $size = fstat($f)['size'] ?? 0;
    if ($size > 131072) { fseek($f, -131072, SEEK_END); fgets($f); }
    $raw = stream_get_contents($f, 131072); fclose($f);
    if (!is_string($raw)) return [];
    // Only complete lines: the backend can be writing while Cockpit polls.
    if (!str_ends_with($raw, "\n")) $raw = substr($raw, 0, (int)strrpos($raw, "\n"));
    return explode("\n", $raw);
}
function dc_nxdnd_rows(array $lines, string $tz): array {
    $rows = []; $open = [];
    foreach ($lines as $line) {
        if (!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) NXDN (RX|TX) (BEGIN|ID|DEST|END) (.*)$/D', $line, $m)) continue;
        [, $stamp, $dir, $event, $fields] = $m;
        try { $dt = new DateTimeImmutable($stamp, new DateTimeZone('UTC')); $display = $dt->setTimezone(new DateTimeZone($tz))->format('H:i:s M d'); } catch (Throwable $e) { continue; }
        if ($event === 'BEGIN' && preg_match('/^src=(unknown|[1-9][0-9]{0,7}) dst=([1-9][0-9]{0,7})$/D', $fields, $v) && dc_nxdnd_id($v[2]) && ($v[1] === 'unknown' || dc_nxdnd_id($v[1]))) {
            $row = ['utc'=>$stamp,'time'=>$display,'mode'=>'NXDN','callsign'=>$v[1]==='unknown'?'--':$v[1],'target'=>'TG '.$v[2],'src'=>$dir==='RX'?'Net':'LNet','dur'=>'--','loss'=>'--','ber'=>'--'];
            $row['identity_confidence'] = $v[1] === 'unknown' ? 'nxdnd_unknown' : 'nxdnd_source_id';
            $rows[] = dc_enrich_row_identity($row); $open[$dir] = count($rows)-1; continue;
        }
        if (!isset($open[$dir])) continue;
        $i = $open[$dir];
        if ($dir === 'RX' && $event === 'ID' && preg_match('/^src=([1-9][0-9]{0,7})$/D', $fields, $v) && dc_nxdnd_id($v[1])) {
            // Don't manufacture an identity or merge a second source into this row.
            if ($rows[$i]['callsign'] === '--') {
                $rows[$i]['callsign'] = $v[1]; $rows[$i]['identity_confidence'] = 'nxdnd_source_id';
                $rows[$i] = dc_enrich_row_identity($rows[$i]);
            }
        } elseif ($dir === 'RX' && $event === 'DEST' && preg_match('/^dst=([1-9][0-9]{0,7})$/D', $fields, $v) && dc_nxdnd_id($v[1])) {
            $rows[$i]['nxdn_received_destination'] = $v[1];
        } elseif ($event === 'END' && preg_match('/^frames=([0-9]{1,9})$/D', $fields, $v)) {
            $rows[$i]['dur'] = number_format((int)$v[1] * 0.02, 2, '.', ''); unset($open[$dir]);
        }
    }
    // An unidentified live stream can show activity but must not create a
    // fabricated last-heard station or an unreconcilable persisted history row.
    $rows = array_values(array_filter($rows, fn($r) => $r['callsign'] !== '--'));
    return array_slice(array_reverse($rows), 0, 60);
}
function dc_adapter_nxdnd(string $tz, ?array $roots = null, string $proc = '/proc'): array {
    $s = dc_nxdnd_active_observation($roots, $proc);
    $idle = dc_idle_adapter('NXDN'); $idle['adapter'] = 'nxdnd';
    if (!$s) return $idle;
    $root = $s['root']; $target = 'TG '.$s['target'];
    $rows = dc_nxdnd_rows(dc_nxdnd_tail($root.'/logs/nxdnd.log'), $tz);
    $last = '--';
    // The effective INI is root-published, contains only identity/audio settings,
    // and is already verified against the running process by the observation.
    $path = $root.'/run/nxdnd-effective.ini';
    $cfg = dc_nxdnd_trusted_file($path) && @filesize($path) <= 16384 ? @parse_ini_file($path,true,INI_SCANNER_RAW) : false;
    $ownId = is_array($cfg) ? (string)($cfg['identity']['source_id'] ?? '') : '';
    $ownCall = is_array($cfg) ? strtoupper(trim((string)($cfg['identity']['callsign'] ?? ''))) : '';
    foreach ($rows as &$r) {
        // TG10 is always built-in local Parrot in NXDND. Do not reclassify old
        // external traffic when the current target changes to TG10.
        if ($r['src'] === 'Net' && $r['target'] === 'TG 10') { $r['src'] = 'Local'; $r['nxdn_local_echo'] = true; }
        if (in_array($r['src'], ['LNet', 'Local'], true) && dc_nxdnd_id($ownId) && $r['callsign'] === $ownId && dc_is_callsign_like($ownCall)) $r['nxdn_local_call'] = $ownCall;
        $r = dc_enrich_row_identity($r);
    }
    unset($r);
    foreach ($rows as $r) { if (($r['src'] ?? '') === 'Net' && ($r['target'] ?? '') === $target) { $last = $r['callsign_display'] ?? $r['callsign']; break; } }
    return ['adapter'=>'nxdnd','provider'=>'NXDN','network'=>'NXDN','connection_state'=>'Connected',
        'path_label'=>'NXDND + direct USRP','target_display'=>$target,
        'target_note'=>$s['mode'] === 'local_parrot' ? '(native local Parrot; no reflector)' : '(native NXDN reflector)',
        'last_heard'=>$last,'rows'=>$rows,'left_label'=>'Current Target','left_value'=>$target,
        'signal_epoch'=>time(),'observer_root'=>$root];
}
