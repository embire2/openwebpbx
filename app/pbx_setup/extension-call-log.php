<?php
if(!isset($admin,$key,$e) || empty($showCallLog) || $key==='new'){http_response_code(404);exit;}
$logPage=max(0,min(10000,(int)($_GET['log_page']??0)));
$logUrl=static fn(int $p)=>'?'.http_build_query(['view'=>isset($access)?'people':'users','edit'=>$key,'log_page'=>$p]).'#call-log';
try{$logZone=new DateTimeZone($c['timezone']??'Africa/Johannesburg');}catch(Exception){$logZone=new DateTimeZone('Africa/Johannesburg');}
$log=$admin->extensionCallLog($key,$logPage);
?>
<section data-panel="call-log" id="call-log" aria-label="Call Log" hidden>
  <h3>Call Log · <?= $e($key) ?></h3>
  <p class="setup-hint">Completed calls in <?= $e($logZone->getName()) ?>. Talk time excludes ringing, recorded holds and PBX voicemail. Unknown means the record cannot confirm a connection.</p>
  <nav class="setup-actions" aria-label="Call Log pages">
    <a class="setup-button" href="<?= $e($logUrl(0)) ?>">Latest calls</a>
    <?php if($logPage>0): ?><a class="setup-button" rel="prev" href="<?= $e($logUrl($logPage-1)) ?>">Newer</a><?php endif; ?>
    <span>Page <?= $logPage+1 ?></span>
    <?php if($log['more'] && $logPage<10000): ?><a class="setup-button" rel="next" href="<?= $e($logUrl($logPage+1)) ?>">Older</a><?php endif; ?>
  </nav>
  <?php if(!$log['rows']): ?><p>No calls on this page.</p><?php else: ?>
  <div class="setup-table-wrap">
    <table class="setup-table" aria-label="Completed calls">
      <thead><tr><th>Date and time</th><th>Direction</th><th>Caller (CLI)</th><th>To</th><th>Status</th><th>Answered</th><th>Talk time</th></tr></thead>
      <tbody>
      <?php foreach($log['rows'] as $call):
        $direction=match($call['call_type']){
            'Outbound','3'=>'Outgoing','Inbound','1','2'=>'Incoming',
            'InternalOutbound'=>'Internal out','InternalInbound'=>'Internal in',default=>'Unknown'
        };
        $outgoing=in_array($direction,['Outgoing','Internal out'],true);
        $party=trim((string)$call['party_number']);
        if($party==='')$party='Unavailable';
        $seconds=$call['talk_seconds'];
        $duration=$seconds===null?'Unknown':sprintf('%02d:%02d:%02d',intdiv($seconds,3600),intdiv($seconds,60)%60,$seconds%60);
        $timestamp=!empty($call['start_time'])?strtotime($call['start_time']):false;
      ?>
        <tr>
          <td><?= $timestamp===false?'Unknown':$e((new DateTimeImmutable('@'.$timestamp))->setTimezone($logZone)->format('d M Y H:i:s')) ?></td>
          <td><?= $direction ?></td>
          <td><?= $e($direction==='Unknown'?'Unknown':($outgoing?$key:$party)) ?></td>
          <td><?= $e($direction==='Unknown'?'Unknown':($outgoing?$party:$key)) ?></td>
          <td><?= $e($call['end_status']) ?></td>
          <td><?= $call['answered']===null?'Unknown':($call['answered']?'Yes':'No') ?></td>
          <td><?= $duration ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
