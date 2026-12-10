<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;

class DatabaseBackupSchedule
{
    private const SETTINGS_KEY = 'database_backup_schedule';

    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function settings(): array
    {
        $configured = config('hris_backup.schedule', []);
        $stored = Schema::hasTable('system_settings')
            ? SystemSetting::find(self::SETTINGS_KEY)?->value
            : null;
        $stored = is_array($stored) ? $stored : [];

        $frequency = $stored['frequency'] ?? $configured['frequency'] ?? 'daily';
        $time = $stored['time'] ?? $configured['time'] ?? '02:00';
        $weekday = (int) ($stored['weekday'] ?? $configured['weekday'] ?? 1);
        $monthDay = (int) ($stored['month_day'] ?? $configured['month_day'] ?? 1);
        $retentionDays = (int) ($stored['retention_days'] ?? $configured['retention_days'] ?? 0);

        return [
            'enabled' => (bool) ($stored['enabled'] ?? $configured['enabled'] ?? true),
            'frequency' => in_array($frequency, ['daily', 'weekly', 'monthly'], true) ? $frequency : 'daily',
            'time' => preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', (string) $time) ? $time : '02:00',
            'timezone' => 'Asia/Manila',
            'weekday' => $weekday >= 1 && $weekday <= 7 ? $weekday : 1,
            'month_day' => $monthDay >= 1 && $monthDay <= 28 ? $monthDay : 1,
            'retention_days' => in_array($retentionDays, [0, 7, 14, 30, 60, 90, 180, 365], true) ? $retentionDays : 0,
        ];
    }

    public function save(array $settings, User $actor): void
    {
        $value = [
            'enabled' => (bool) $settings['enabled'],
            'frequency' => $settings['frequency'],
            'time' => $settings['time'],
            'timezone' => 'Asia/Manila',
            'weekday' => (int) $settings['weekday'],
            'month_day' => (int) $settings['month_day'],
            'retention_days' => (int) $settings['retention_days'],
        ];

        SystemSetting::updateOrCreate(['key' => self::SETTINGS_KEY], [
            'value' => $value,
            'updated_by' => $actor->id,
        ]);
        $this->auditLogger->record('settings.database_backup_schedule_updated', null, $value);
    }

    public function register(Schedule $schedule): void
    {
        $schedule->call(fn () => app(DatabaseBackupService::class)->recordSchedulerHeartbeat())
            ->everyMinute()
            ->name('hris-backup-scheduler-heartbeat')
            ->withoutOverlapping();

        $settings = $this->settings();
        if (! $settings['enabled']) {
            return;
        }

        $event = $schedule->command('hris:backup --source=scheduled')
            ->timezone($settings['timezone'])
            ->withoutOverlapping();

        match ($settings['frequency']) {
            'weekly' => $event->weeklyOn($settings['weekday'] % 7, $settings['time']),
            'monthly' => $event->monthlyOn($settings['month_day'], $settings['time']),
            default => $event->dailyAt($settings['time']),
        };
    }

    public function nextRunAt(?Carbon $reference = null): ?Carbon
    {
        $settings = $this->settings();
        if (! $settings['enabled']) {
            return null;
        }

        $timezone = $settings['timezone'];
        $now = ($reference ?? Carbon::now($timezone))->copy()->setTimezone($timezone);
        $time = $settings['time'];

        if ($settings['frequency'] === 'daily') {
            $next = $now->copy()->startOfDay()->setTimeFromTimeString($time);
            return $next->greaterThan($now) ? $next : $next->addDay();
        }

        if ($settings['frequency'] === 'weekly') {
            $dayOffset = ($settings['weekday'] - $now->dayOfWeekIso + 7) % 7;
            $next = $now->copy()->startOfDay()->addDays($dayOffset)->setTimeFromTimeString($time);
            return $next->greaterThan($now) ? $next : $next->addWeek();
        }

        $next = $now->copy()->startOfMonth();
        $next->setDay(min($settings['month_day'], $next->daysInMonth))->setTimeFromTimeString($time);
        if ($next->lessThanOrEqualTo($now)) {
            $next = $now->copy()->startOfMonth()->addMonthNoOverflow();
            $next->setDay(min($settings['month_day'], $next->daysInMonth))->setTimeFromTimeString($time);
        }

        return $next;
    }

    public function healthStatus(array $settings, array $state, ?Carbon $reference = null): string
    {
        if (! $settings['enabled']) {
            return 'disabled';
        }

        $now = ($reference ?? Carbon::now('Asia/Manila'))->copy()->setTimezone('Asia/Manila');
        $lastFailure = $state['last_failure_at'] ?? null;
        $lastSuccess = $state['last_success_at'] ?? null;
        if (($state['last_result'] ?? null) === 'failed'
            && is_string($lastFailure)
            && (! is_string($lastSuccess) || Carbon::parse($lastFailure)->greaterThanOrEqualTo(Carbon::parse($lastSuccess)))) {
            return 'failed';
        }

        $heartbeat = $state['heartbeat_at'] ?? null;
        if (! is_string($heartbeat) || Carbon::parse($heartbeat)->lessThan($now->copy()->subMinutes(3))) {
            return 'scheduler_not_verified';
        }

        if (($state['last_result'] ?? null) !== 'succeeded'
            || ! is_string($lastSuccess)
            || ! is_string($state['last_execution_at'] ?? null)
            || ! is_string($state['last_backup_id'] ?? null)) {
            return 'pending';
        }

        return 'enabled';
    }
}
