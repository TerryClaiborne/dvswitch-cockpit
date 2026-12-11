<?php
declare(strict_types=1);
// Native YSF observer integrated into the full Cockpit resolver with the
// YSFD lifecycle publisher. Uses the accepted native observer trust contract.
function dc_ysfd_target(string $value): bool {
    return preg_match('/^[A-Za-z0-9_. -]{1,40}$/D', $value) === 1 && trim($value) === $value;
}
function dc_ysfd_call(string $value): bool {
    return $value !== 'UNKNOWN' && preg_match('/^[A-Z0-9][A-Z0-9\/ -]{0,9}$/D',$value) === 1 && dc_is_callsign_like($value);
}
function dc_ysfd_observation(string $root, string $proc='/proc'): array {
    $path=$root.'/run/alltune2-ysfd.state';
    if (!dc_nxdnd_trusted_file($path) || @filesize($path)>4096) return [];
    $s=@parse_ini_file($path,false,INI_SCANNER_RAW);
    if (!is_array($s) || ($s['format']??'')!=='alltune2-observation-v1' || ($s['active']??'')!=='true') return [];
    $pid=(string)($s['pid']??''); $ticks=(string)($s['start_ticks']??''); $target=(string)($s['target']??''); $wire=(string)($s['wire_target']??''); $mode=(string)($s['mode']??'');
    if (!preg_match('/^[1-9][0-9]{0,9}$/D',$pid)||!preg_match('/^[1-9][0-9]{0,19}$/D',$ticks)||!preg_match('~^[A-Za-z0-9][A-Za-z0-9_. /:-]{0,259}$~D',$target)||!dc_ysfd_target($wire)||!in_array($mode,['ysf','fcs','parrot'],true)||($mode==='parrot'&&$wire!=='00001')||($mode==='fcs'&&!preg_match('/^FCS[0-9]{5}$/D',$wire))) return [];
    $cmd=explode("\0",(string)@file_get_contents($proc.'/'.$pid.'/cmdline'));
    if (!in_array($cmd[0]??'',[$root.'/ysfd/bin/ysfd-arm64',$root.'/ysfd/bin/ysfd-amd64'],true)||($cmd[1]??'')!=='--config'||($cmd[2]??'')!==$root.'/run/ysfd-effective.ini') return [];
    $stat=(string)@file_get_contents($proc.'/'.$pid.'/stat');$end=strrpos($stat,')');if($end===false)return [];
    $fields=preg_split('/\s+/',trim(substr($stat,$end+1)));
    if(($fields[19]??'')!==$ticks||in_array($fields[0]??'',['Z','X','x'],true))return [];
    return compact('pid','target','wire','mode','root');
}
function dc_ysfd_rows(array $lines,string $tz): array {
    $rows=[];$open=[];
    foreach($lines as $line){
        if(!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) YSF (RX|TX) (BEGIN|IDENTITY|END) (.*)$/D',$line,$m))continue;
        [, $utc,$dir,$event,$fields]=$m;
        try{$time=(new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz))->format('H:i:s M d');}catch(Throwable $e){continue;}
        if($event==='BEGIN'&&preg_match('/^src=([A-Z0-9\/ -]{1,10}) dst=(.{1,40}) mode=(DN|VD1|VW) dgid=([0-9]{1,3})$/D',$fields,$v)&&dc_ysfd_target($v[2])&&(int)$v[4]<=127){
            $callsign=dc_ysfd_call($v[1])?$v[1]:'--';$target=$v[2];$src=$dir==='RX'?($target==='00001'?'Local':'Net'):'LNet';$mode='YSF';$dur=$loss=$ber='--';
            // No DMR numerical ID translation for YSF callsign fields.
            $row=compact('utc','time','mode','callsign','target','src','dur','loss','ber');
            $row['ysf_voice_mode']=$v[3];$row['ysf_dgid']=(int)$v[4];
            $rows[]=dc_enrich_row_identity($row);$open[$dir]=count($rows)-1;continue;
        }
        if(!isset($open[$dir]))continue;$i=$open[$dir];
        if($event==='IDENTITY'&&$dir==='RX'&&$rows[$i]['callsign']==='--'&&preg_match('/^src=([A-Z0-9\/ -]{1,10})$/D',$fields,$v)&&dc_ysfd_call($v[1])){
            $rows[$i]['callsign']=$v[1];$rows[$i]=dc_enrich_row_identity($rows[$i]);
        }elseif($event==='END'&&preg_match('/^frames=([0-9]{1,9})$/D',$fields,$v)){
            $rows[$i]['dur']=number_format((int)$v[1]*0.02,2,'.','');unset($open[$dir]);
        }
    }
    return array_slice(array_reverse($rows),0,60);
}
function dc_adapter_ysfd(string $tz,?array $roots=null,string $proc='/proc'): array {
    $observations=[];foreach($roots??dc_nxdnd_roots() as $root){$s=dc_ysfd_observation($root,$proc);if($s)$observations[]=$s;}
    $idle=dc_idle_adapter('YSF');$idle['adapter']='ysfd';if(count($observations)!==1)return $idle;
    $s=$observations[0];$root=$s['root'];$target=$s['target'];$rows=dc_ysfd_rows(dc_nxdnd_tail($root.'/logs/ysfd.log'),$tz);foreach($rows as &$row){if($row['target']===$s['wire'])$row['target']=$target;}unset($row);$last='--';$voice='--';$dgid=null;
    foreach($rows as $r){if($r['target']!==$target)continue;if($voice==='--'){$voice=$r['ysf_voice_mode'];$dgid=$r['ysf_dgid'];}if(in_array($r['src'],['Net','Local'],true)&&$r['callsign']!=='--'){$last=$r['callsign_display']??$r['callsign'];break;}}
    return ['adapter'=>'ysfd','provider'=>'YSF','network'=>'YSF','connection_state'=>'Connected','path_label'=>'YSFD + direct USRP','target_display'=>$target,'target_note'=>($s['mode']==='parrot'?'Native local Parrot':($s['mode']==='fcs'?'Native FCS room':'Native YSF reflector')).($dgid===null?'':' · '.$voice.' · DG-ID '.$dgid),'last_heard'=>$last,'rows'=>$rows,'left_label'=>'Current Target','left_value'=>$target,'signal_epoch'=>time(),'observer_root'=>$root,'last_voice_mode'=>$voice];
}

function dc_ysfd_active_observation(): array { $found=[];foreach(dc_nxdnd_roots() as $root){$o=dc_ysfd_observation($root);if($o)$found[]=$o;}return count($found)===1?$found[0]:[]; }
