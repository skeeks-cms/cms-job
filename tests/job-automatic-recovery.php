<?php
use yii\db\Query;
use skeeks\cms\job\models\CmsJobRun;
use Symfony\Component\Process\Process;
// Included only by job-release-install.php, after the disposable schema is built.
$lost = $app->jobs->push('release.recovery');
$cancelled = $app->jobs->push('release.recovery');
$exhausted = $app->jobs->push('release.fixture');
$live = $app->jobs->push('release.fixture');
foreach ([$lost,$cancelled,$exhausted,$live] as $run) {
    $app->jobRunStore->claim((int)$run->id,'lost-test-worker',120);
}
$ids=array_map(static fn($r)=>(int)$r->id,[$lost,$cancelled,$exhausted]);
CmsJobRun::updateAll(['lease_until'=>time()-2],['id'=>$ids]);
CmsJobRun::updateAll(['cancel_requested_at'=>time()],['id'=>$cancelled->id]);
// This disposable queue now models consumed messages whose owner vanished.
$db->createCommand()->delete('{{%cms_queue}}')->execute();
$worker = new Process([PHP_BINARY,__DIR__.'/fixtures/release-worker.php','cms-job/worker','--queue=default','--once=1'],null,null,null,15);
$worker->run();
foreach ([$lost,$cancelled,$exhausted,$live] as $run) $run->refresh();
releaseCheck($worker->getExitCode()===0,'idle worker automatically runs recovery');
releaseCheck($lost->status==='queued','expired safe run requeued without manual reap');
releaseCheck($cancelled->status==='cancelled' && $cancelled->dedup_active===null,'cancelled lost run finalized without retry');
releaseCheck($exhausted->status==='timed_out' && $exhausted->dedup_active===null,'exhausted run releases overlap guard');
releaseCheck($live->status==='running','live lease remains untouched');
releaseCheck((new Query())->from('{{%cms_queue}}')->count()==1,'recovery publishes exactly one safe retry');
$worker->run();
releaseCheck((new Query())->from('{{%cms_queue}}')->count()==1,'second recovery does not duplicate delivery');
$worker = new Process([PHP_BINARY,__DIR__.'/fixtures/release-worker.php','cms-job/worker','--queue=maintenance','--once=1'],null,null,null,15);
$worker->run();$lost->refresh();
releaseCheck($lost->status==='succeeded' && (int)$lost->attempt===2,'automatic retry reaches handler');
$app->jobRunStore->finish((int)$live->id,(string)$live->execution_token,['status'=>'succeeded','dedup_active'=>null]);
// A queued run whose message was acknowledged without a claim is woken exactly once.
$orphan = $app->jobs->push('release.fixture');
$waiting = $app->jobs->push('release.fixture');
$fresh = $app->jobs->push('release.fixture');
$messages = static function ($run) use ($db) {
    return (int)(new Query())->from('{{%cms_queue}}')->where(['like', 'job', '%"runId":'.(int)$run->id.',%', false])->count('*', $db);
};
$db->createCommand()->delete('{{%cms_queue}}', ['like', 'job', '%"runId":'.(int)$orphan->id.',%', false])->execute();
$db->createCommand()->delete('{{%cms_queue}}', ['like', 'job', '%"runId":'.(int)$fresh->id.',%', false])->execute();
CmsJobRun::updateAll(['available_at' => time() - 1000, 'updated_at' => time() - 1000], ['id' => [$orphan->id, $waiting->id]]);
releaseCheck($app->jobPublisher->hasMessage((int)$orphan->id, 'maintenance') === false
    && $app->jobPublisher->hasMessage((int)$waiting->id, 'maintenance') === true
    && $app->jobPublisher->hasMessage((int)$waiting->id, 'unknown-lane') === null, 'transport answers whether a run has a message');
$recovered = $app->jobRunStore->recoverLostMessages();
releaseCheck($recovered['republished'] === 1 && $messages($orphan) === 1 && $messages($waiting) === 1, 'lost message is republished once, a waiting message is left alone');
releaseCheck($messages($fresh) === 0, 'a run inside the grace period is not touched');
releaseCheck((new Query())->from('{{%cms_job_run_event}}')->where(['cms_job_run_id' => $orphan->id, 'level' => 'warning'])->exists($db), 'recovery leaves a warning in the run history');
CmsJobRun::updateAll(['updated_at' => time() - 1000], ['id' => $orphan->id]);
releaseCheck($app->jobRunStore->recoverLostMessages()['republished'] === 0 && $messages($orphan) === 1, 'second recovery does not duplicate the republished message');
$worker = new Process([PHP_BINARY,__DIR__.'/fixtures/release-worker.php','cms-job/worker/reap'],null,null,null,15);
$worker->run();
releaseCheck($worker->getExitCode() === 0 && strpos($worker->getOutput(), 'потерянных сообщений восстановлено: 0') !== false, 'reap command reports lost-message recovery');
foreach ([$orphan, $waiting, $fresh] as $run) { $app->jobs->cancel($run); }
$db->createCommand()->delete('{{%cms_queue}}', ['or',
    ['like', 'job', '%"runId":'.(int)$orphan->id.',%', false],
    ['like', 'job', '%"runId":'.(int)$waiting->id.',%', false],
])->execute();
