<?php

namespace Tests\Feature;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    /** Hitung berapa kali tugas terpanggil dalam sehari bila cron hosting berjalan tiap $step menit. */
    private function runsPerDay(Event $event, int $step): int
    {
        $cron = new CronExpression($event->expression);
        $runs = 0;
        foreach (range(0, 23) as $hour) {
            for ($minute = 0; $minute < 60; $minute += $step) {
                $at = Carbon::create(2026, 12, 20, $hour, $minute, 0, $event->timezone ?: 'UTC');
                $runs += $cron->isDue($at) ? 1 : 0;
            }
        }

        return $runs;
    }

    private function event(array $events, string $name): Event
    {
        foreach ($events as $event) {
            if (str_contains((string) ($event->command ?? ''), $name) || $event->description === $name) {
                return $event;
            }
        }
        $this->fail("Jadwal $name tidak ditemukan.");
    }

    public function test_every_task_still_runs_when_hosting_cron_ticks_every_five_or_six_minutes(): void
    {
        $this->app->make(Kernel::class)->all();
        $events = $this->app->make(Schedule::class)->events();
        $this->assertNotEmpty($events);
        foreach ([5, 6] as $step) {
            foreach ($events as $event) {
                $this->assertGreaterThan(0, $this->runsPerDay($event, $step), ($event->description ?: $event->command)." tidak pernah jalan dengan cron */$step");
            }
            $this->assertSame(1, $this->runsPerDay($this->event($events, 'h2h:reconcile'), $step));
            $this->assertSame(48, $this->runsPerDay($this->event($events, 'h2h:sync'), $step));
        }
    }
}
