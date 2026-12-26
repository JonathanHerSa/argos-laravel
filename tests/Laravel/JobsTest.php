<?php

namespace Argos\Tests\Laravel;

use Argos\Core\Buffer\MessageBuffer;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;

class JobsTest extends TestCase
{
    protected function defineRoutes($router)
    {
        $router->post('/resumenes/{id}', fn () => 'ok');
        $router->post('/roto', fn () => response('no', 500));
    }

    public function test_a_scheduled_task_reports_its_start_and_its_end_with_the_cron(): void
    {
        $task = $this->app->make(Schedule::class)->command('inspire')->cron('50 7 * * 1-5')->timezone('America/Mexico_City');
        event(new ScheduledTaskStarting($task));
        $task->exitCode = 0;
        event(new ScheduledTaskFinished($task, 1.5));

        [$start, $end] = $this->argos->bodies('jobs');
        $this->assertSame(['inspire', 'start', '50 7 * * 1-5', 'America/Mexico_City'], [$start['name'], $start['state'], $start['schedule'], $start['timezone']]);
        $this->assertSame(['success', 1500], [$end['state'], $end['durationMs']]);
    }

    public function test_a_background_task_ends_when_the_background_run_ends(): void
    {
        $task = $this->app->make(Schedule::class)->command('inspire')->runInBackground();
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.1));
        $this->assertCount(1, $this->argos->bodies('jobs'));

        $task->exitCode = 1;
        event(new ScheduledBackgroundTaskFinished($task));
        $this->assertSame('failed', $this->argos->bodies('jobs')[1]['state']);
    }

    public function test_a_task_that_throws_reports_the_class_and_not_the_message(): void
    {
        $task = $this->app->make(Schedule::class)->call(fn () => null)->description('purga');
        event(new ScheduledTaskFailed($task, new \RuntimeException('ana@example.com')));

        $body = $this->argos->bodies('jobs')[0];
        $this->assertSame(['purga', 'failed', 'RuntimeException'], [$body['name'], $body['state'], $body['message']]);
    }

    public function test_the_next_run_sends_what_an_earlier_one_could_not(): void
    {
        $pending = ['name' => 'purga', 'state' => 'success', 'at' => '2026-12-26T12:00:00Z'];
        $this->app->make(MessageBuffer::class)->push([['jobs', $pending]]);

        $this->post('/resumenes/5', [], ['User-Agent' => 'Google-Cloud-Scheduler'])->assertOk();

        $bodies = $this->argos->bodies('jobs');
        $this->assertSame(['POST /resumenes/:id', 'purga'], array_column($bodies, 'name'));
        $this->assertNotEmpty($bodies[0]['at']);
    }

    public function test_requests_from_cloud_scheduler_are_jobs_and_others_are_not(): void
    {
        $this->post('/resumenes/5')->assertOk();
        $this->assertSame([], $this->argos->bodies('jobs'));

        $this->post('/resumenes/5', [], ['User-Agent' => 'Google-Cloud-Scheduler'])->assertOk();
        $this->post('/roto', [], ['User-Agent' => 'Google-Cloud-Scheduler'])->assertStatus(500);
        $this->app->terminate();

        $bodies = $this->argos->bodies('jobs');
        $this->assertSame(['POST /resumenes/:id', 'success'], [$bodies[0]['name'], $bodies[0]['state']]);
        $this->assertSame(['POST /roto', 'failed', 'HTTP 500'], [$bodies[1]['name'], $bodies[1]['state'], $bodies[1]['message']]);
    }
}
