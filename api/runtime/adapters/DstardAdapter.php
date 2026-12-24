<?php
declare(strict_types=1);
// Native DSTAR observer integrated into the full Cockpit resolver with the
// DSTARD lifecycle publisher. Uses the accepted native observer trust contract.
function dc_dstard_target(string $value): bool {
    return preg_match('/^(REF|XRF|DCS|XLX)[A-Z0-9]{3} [A-Z]$/D', $value) === 1 && trim($value) === $value;
}
function dc_dstard_call(string $value): bool {
    return $value !== 'UNKNOWN' && preg_match('/^[A-Z0-9][A-Z0-9\/ -]{0,9}$/D',$value) === 1 && dc_is_callsign_like($value);
}
function dc_dstard_observation(string $root, string $proc='/proc'): array {
    $path=$root.'/run/alltune2-dstard.state';
    if (!dc_nxdnd_trusted_file($path) || @filesize($path)>4096) return [];
    $s=@parse_ini_file($path,false,INI_SCANNER_RAW);
    if (!is_array($s) || ($s['format']??'')!=='alltune2-observation-v1' || ($s['active']??'')!=='true') return [];
    $pid=(string)($s['pid']??''); $ticks=(string)($s['start_ticks']??''); $target=(string)($s['target']??''); $wire=(string)($s['wire_target']??''); $mode=(string)($s['mode']??'');
    if (!preg_match('/^[1-9][0-9]{0,9}$/D',$pid)||!preg_match('/^[1-9][0-9]{0,19}$/D',$ticks)||!preg_match('~^(?:REF|XRF|DCS|XLX)[A-Z0-9]{3} ?[A-Z]L?(?::(?:DPLUS|DEXTRA|DCS))?$~D',$target)||!dc_dstard_target($wire)||!in_array($mode,['dplus','dextra','dcs'],true)) return [];
    if (!preg_match('~^((?:REF|XRF|DCS|XLX)[A-Z0-9]{3}) ?([A-Z])L?(?::(DPLUS|DEXTRA|DCS))?$~D',$target,$parts) || $wire!==$parts[1].' '.$parts[2] || (isset($parts[3]) && strtolower($parts[3])!==$mode)) return [];
    $native=['REF'=>'dplus','XRF'=>'dextra','DCS'=>'dcs'];$prefix=substr($wire,0,3);if(isset($native[$prefix])&&$native[$prefix]!==$mode)return [];
    $cmd=explode("\0",(string)@file_get_contents($proc.'/'.$pid.'/cmdline'));
    if (!in_array($cmd[0]??'',[$root.'/dstard/bin/dstard-arm64',$root.'/dstard/bin/dstard-amd64'],true)||($cmd[1]??'')!=='--config'||($cmd[2]??'')!==$root.'/run/dstard-effective.ini') return [];
    $stat=(string)@file_get_contents($proc.'/'.$pid.'/stat');$end=strrpos($stat,')');if($end===false)return [];
    $fields=preg_split('/\s+/',trim(substr($stat,$end+1)));
    if(($fields[19]??'')!==$ticks||in_array($fields[0]??'',['Z','X','x'],true))return [];
    $sessionSince = (int)@filemtime($path);
    return compact('pid','target','wire','mode','root','sessionSince');
}
function dc_dstard_rows(array $lines,string $tz,string $target,int $sessionSince=0): array {
    $rows=[];$open=[];
    foreach($lines as $line){
        if(!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) DSTAR (RX|TX) (BEGIN|END) (.*)$/D',$line,$m))continue;
        [, $utc,$dir,$event,$fields]=$m;
        try{$time=(new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz))->format('H:i:s M d');}catch(Throwable $e){continue;}
        if($event==='BEGIN'&&preg_match('~^src=([A-Z0-9/ -]{1,8})$~D',$fields,$v)){
            $callsign=dc_dstard_call($v[1])?$v[1]:'--';$src=$dir==='RX'?'Net':'LNet';$mode='D-Star';$dur=$loss=$ber='--';
            $row=compact('utc','time','mode','callsign','target','src','dur','loss','ber');$rows[]=dc_enrich_row_identity($row);$open[$dir]=count($rows)-1;
        }elseif($event==='END'&&isset($open[$dir])){if(preg_match('/^duration=([0-9]+\.[0-9]{2})$/D',$fields,$v))$rows[$open[$dir]]['dur']=$v[1];unset($open[$dir]);}
    }
    // Only the still-open receive event of the verified current session can
    // be labelled RX. Completed and pre-session rows keep their old duration.
    if ($sessionSince > 0 && isset($open['RX'])) {
        $idx=$open['RX'];
        try {
            $epoch=(new DateTimeImmutable($rows[$idx]['utc'],new DateTimeZone('UTC')))->getTimestamp();
            if ($epoch >= $sessionSince && $epoch <= time()) $rows[$idx]['dur']='RX';
        } catch (Throwable $e) {}
    }
    return array_slice(array_reverse($rows),0,60);
}
function dc_adapter_dstard(string $tz,?array $roots=null,string $proc='/proc'): array {
    $observations=[];foreach($roots??dc_nxdnd_roots() as $root){$s=dc_dstard_observation($root,$proc);if($s)$observations[]=$s;}
    $idle=dc_idle_adapter('D-Star');$idle['adapter']='dstard';if(count($observations)!==1)return $idle;
    $s=$observations[0];$root=$s['root'];$target=$s['target'];$rows=dc_dstard_rows(dc_nxdnd_tail($root.'/logs/dstard-events.log'),$tz,$target,(int)$s['sessionSince']);$last='--';
    foreach($rows as $r){if($r['src']==='Net'&&$r['callsign']!=='--'){$last=$r['callsign_display']??$r['callsign'];break;}}
    return ['adapter'=>'dstard','provider'=>'D-Star','network'=>'D-Star','connection_state'=>'Connected','path_label'=>'DSTARD + direct USRP','target_display'=>$target,'target_note'=>'Native '.strtoupper($s['mode']),'last_heard'=>$last,'rows'=>$rows,'left_label'=>'Current Target','left_value'=>$target,'signal_epoch'=>time(),'observer_root'=>$root];
}
function dc_dstard_active_observation(): array { $found=[];foreach(dc_nxdnd_roots() as $root){$o=dc_dstard_observation($root);if($o)$found[]=$o;}return count($found)===1?$found[0]:[]; }
