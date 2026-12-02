<?php if(!isset($admin,$operations,$view)){http_response_code(404);exit;} ?>
<?php if($view==='callbacks'): ?>
<p>Callers can press 2 while waiting. The queue calls an available agent first, then connects the caller.</p>
<?php $rows=[];foreach($operations->jobs('callback') as $job){
    ob_start();if(in_array($job['state'],['waiting','starting','failed'],true)): ?><form method="post"><?php $csrf(); ?><input type="hidden" name="action" value="job_action"><input type="hidden" name="job" value="<?= $e($job['job_uuid']) ?>"><button class="setup-button" name="job_action" value="<?= $job['state']==='failed'?'retry':'cancel' ?>"><?= $job['state']==='failed'?'Retry':'Cancel' ?></button></form><?php endif;$buttons=ob_get_clean();
    $queue=$find($c['queues'],$job['queue_number']);$rows[]=[$e($job['created_at']),$e($queue['name']??$job['queue_number']),$e($job['target_number']),$e(ucfirst($job['state'])),$e($job['due_at']),$e($job['attempts'].' / '.$job['max_attempts']),$e($job['last_result']),$buttons];
}$table(['Requested','Queue','Number','Status','Next Attempt','Attempts','Result','Actions'],$rows); ?>
<?php endif; ?>
