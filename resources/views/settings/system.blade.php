@extends('layouts.app')
@section('title', 'System settings')
@section('content')
    <div class="page-heading"><div><span class="eyebrow">SYSTEM SETTINGS</span><h1>System settings</h1><p>Configure municipal work schedules and explicit alternate leave reviewers.</p></div></div>
    <section class="panel settings-card"><div class="panel-heading"><div><h2>Standard workweek</h2><p>Working-day counts use these selected weekdays and active holidays.</p></div></div>
        <form method="POST" action="{{ route('settings.system.update') }}" class="form-stack" data-confirm-type="form" data-confirm-title="Save System Settings?" data-confirm-message="Save the approved workweek and explicitly configured alternate reviewer assignments? These settings affect leave working-day calculations and review routing." data-confirm-text="Save Settings">@csrf @method('PUT')
            <div class="weekday-grid">@foreach([1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'] as $day=>$name)<label class="choice-card"><input type="checkbox" name="workweek_days[]" value="{{ $day }}" @checked(in_array($day, $workweekDays, true))><span><b>{{ $name }}</b></span></label>@endforeach</div>
            <p class="privacy-note">Configure only the approved municipal work schedule. This setting affects leave working-day calculations.</p>
            <div class="form-grid">
                <label>Alternate Admin / HR reviewer for Admin personal leave
                    <select name="alternate_hr_reviewer_id"><option value="">Not configured</option>@foreach($hrReviewers as $reviewer)<option value="{{ $reviewer->id }}" @selected((string) $alternateHrReviewerId === (string) $reviewer->id)>{{ $reviewer->name }}</option>@endforeach</select>
                    <small>Must be an active Admin account. The applicant cannot review their own application.</small>
                </label>
                <label>Authorized approver for Mayor personal leave
                    <select name="mayor_leave_approver_id"><option value="">Not configured</option>@foreach($designatedApprovers as $approver)<option value="{{ $approver->id }}" @selected((string) $mayorLeaveApproverId === (string) $approver->id)>{{ $approver->name }}</option>@endforeach</select>
                    <small>Only an active Admin explicitly designated for this limited permission is eligible. No approver is assumed.</small>
                </label>
            </div>
            <div class="form-actions"><button class="button button-primary" data-loading-text="Saving…">Save workweek</button></div>
        </form>
    </section>
    <section class="panel panel-spaced"><div class="panel-heading"><div><h2>Leave approval routes</h2><p>Standard applications follow Office Head endorsement → Admin / HR Office certification → Mayor final decision.</p></div></div>
        <div class="workflow-steps"><div><span>1</span><b>Office Head</b><small>Endorse or return</small></div><i>→</i><div><span>2</span><b>Admin · HR Office</b><small>Verify and certify</small></div><i>→</i><div><span>3</span><b>Mayor</b><small>Final decision</small></div></div>
        <p class="privacy-note">Admin applicants require a separately assigned Admin reviewer. Mayor applicants require the separately configured, explicitly designated authority. Missing assignments remain queued and never bypass review.</p>
    </section>
    @php
        $backupWeekdays = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
        $backupStatusLabels = [
            'enabled' => 'Successful',
            'disabled' => 'Disabled',
            'scheduler_not_verified' => 'Scheduler not verified',
            'pending' => 'Pending',
            'failed' => 'Failed',
        ];
        $backupStatusClass = [
            'enabled' => 'is-success',
            'disabled' => 'is-muted',
            'scheduler_not_verified' => 'is-warning',
            'pending' => 'is-warning',
            'failed' => 'is-danger',
        ];
        $backupScheduleDescription = match (true) {
            ! $backupSchedule['enabled'] => 'Automatic backups are disabled.',
            $backupSchedule['frequency'] === 'weekly' => 'Every '.$backupWeekdays[$backupSchedule['weekday']].' at '.$backupSchedule['time'],
            $backupSchedule['frequency'] === 'monthly' => 'Day '.$backupSchedule['month_day'].' of each month at '.$backupSchedule['time'],
            default => 'Daily at '.$backupSchedule['time'],
        };
    @endphp
    <section class="backup-center panel panel-spaced">
        <div class="panel-heading">
            <div>
                <h2>Backup Management Center</h2>
                <p>Manage protected copies of the HRIS database and restore them when needed.</p>
            </div>
        </div>
        <div class="info-note">Backup files are encrypted and kept in private application storage. Automatic backups are reported as successful only after a scheduled backup has completed.</div>

        <div class="backup-overview-grid" aria-label="Backup overview">
            <article class="backup-overview-card">
                <span class="backup-overview-label">BACKUP STATUS</span>
                <span class="backup-status {{ $backupStatusClass[$backupOverview['automatic_status']] }}">
                    {{ $backupStatusLabels[$backupOverview['automatic_status']] }}
                </span>
                <small>{{ $backupScheduleDescription }}</small>
            </article>
            <article class="backup-overview-card">
                <span class="backup-overview-label">LAST SUCCESSFUL BACKUP</span>
                @if($backupOverview['last_successful_backup'])
                    <strong>{{ \Illuminate\Support\Carbon::parse($backupOverview['last_successful_backup']['created_at'])->timezone('Asia/Manila')->format('M j, Y') }}</strong>
                    <small>{{ \Illuminate\Support\Carbon::parse($backupOverview['last_successful_backup']['created_at'])->timezone('Asia/Manila')->format('g:i A') }} · Asia/Manila</small>
                @else
                    <strong>None recorded</strong>
                    <small>No available backup has been created yet.</small>
                @endif
            </article>
            <article class="backup-overview-card">
                <span class="backup-overview-label">NEXT SCHEDULED BACKUP</span>
                @if($backupOverview['next_scheduled_at'])
                    <strong>{{ $backupOverview['next_scheduled_at']->format('M j, Y') }}</strong>
                    <small>{{ $backupOverview['next_scheduled_at']->format('g:i A') }} · Asia/Manila · subject to scheduler health</small>
                @else
                    <strong>Not scheduled</strong>
                    <small>Enable automatic backups to set a next run.</small>
                @endif
            </article>
            <article class="backup-overview-card">
                <span class="backup-overview-label">AVAILABLE BACKUPS</span>
                <strong>{{ number_format($backupOverview['available_count']) }}</strong>
                <small>Encrypted backup files with readable metadata.</small>
            </article>
        </div>

        <section class="backup-section-card">
            <div class="backup-section-heading">
                <div>
                    <h3>Automatic backup settings</h3>
                    <p>Choose how often backups should run. Times use Asia/Manila.</p>
                </div>
            </div>
            <div class="backup-schedule-summary">
                <strong>Current schedule:</strong> {{ $backupScheduleDescription }}
                <span aria-hidden="true">·</span>
                <strong>Next run:</strong> {{ $backupOverview['next_scheduled_at']?->format('M j, Y g:i A') ?? 'Not scheduled' }}
            </div>
            @if($backupOverview['automatic_status'] === 'enabled' && !empty($backupSchedulerState['last_success_at']))
                <p class="backup-health-message">Last scheduled backup completed {{ \Illuminate\Support\Carbon::parse($backupSchedulerState['last_success_at'])->timezone('Asia/Manila')->format('M j, Y g:i A') }}.</p>
            @elseif($backupOverview['automatic_status'] === 'failed')
                <p class="backup-failure-reason">
                    <strong>Last scheduled backup failed{{ !empty($backupSchedulerState['last_failure_at']) ? ' on '.\Illuminate\Support\Carbon::parse($backupSchedulerState['last_failure_at'])->timezone('Asia/Manila')->format('M j, Y g:i A') : '' }}.</strong>
                    {{ $backupSchedulerState['last_failure_reason'] ?? 'Review the application logs for details.' }}
                </p>
            @elseif($backupOverview['automatic_status'] === 'pending')
                <p class="backup-health-message">The scheduler has checked in, but no successful scheduled backup has been recorded yet.</p>
            @elseif($backupOverview['automatic_status'] === 'scheduler_not_verified')
                <p class="backup-health-message">The scheduler has not checked in recently. Automatic backups cannot be confirmed until it runs.</p>
            @else
                <p class="backup-health-message">Automatic backups are disabled.</p>
            @endif
            @if(!empty($backupSchedulerState['monitoring_error']))
                <p class="backup-failure-reason">{{ $backupSchedulerState['monitoring_error'] }}</p>
            @endif
            <p class="privacy-note">Automatic backups run only while Laravel’s scheduler is active. For local testing, keep <code>php artisan schedule:work</code> running.</p>

            <form method="POST" action="{{ route('settings.system.backups.schedule') }}" class="form-stack backup-settings-form" data-backup-schedule-form data-confirm-type="form" data-confirm-title="Save Backup Settings?" data-confirm-message="Save the automatic backup schedule and optional retention period? Retention cleanup will remain manual and requires an explicit confirmation." data-confirm-text="Save Backup Settings">
                @csrf
                @method('PUT')
                <div class="backup-settings-grid">
                    <label class="backup-setting-toggle">
                        <input type="hidden" name="enabled" value="0">
                        <input type="checkbox" name="enabled" value="1" @checked($backupSchedule['enabled'])>
                        <span><strong>Enable automatic backups</strong><small>Scheduler health is reported separately from this setting.</small></span>
                    </label>
                    <label>Backup frequency
                        <select name="frequency" data-backup-frequency required>
                            <option value="daily" @selected($backupSchedule['frequency'] === 'daily')>Daily</option>
                            <option value="weekly" @selected($backupSchedule['frequency'] === 'weekly')>Weekly</option>
                            <option value="monthly" @selected($backupSchedule['frequency'] === 'monthly')>Monthly</option>
                        </select>
                    </label>
                    <label>Preferred execution time
                        <input type="time" name="time" value="{{ $backupSchedule['time'] }}" required>
                    </label>
                    <label data-backup-frequency-control="weekly" @if($backupSchedule['frequency'] !== 'weekly') hidden @endif>Weekly run day
                        <select name="weekday" required>
                            @foreach($backupWeekdays as $day => $weekday)
                                <option value="{{ $day }}" @selected($backupSchedule['weekday'] === $day)>{{ $weekday }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label data-backup-frequency-control="monthly" @if($backupSchedule['frequency'] !== 'monthly') hidden @endif>Monthly run day
                        <select name="month_day" required>
                            @for($day = 1; $day <= 28; $day++)
                                @php
                                    $daySuffix = $day % 100 >= 11 && $day % 100 <= 13 ? 'th' : match ($day % 10) { 1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th' };
                                @endphp
                                <option value="{{ $day }}" @selected($backupSchedule['month_day'] === $day)>{{ $day }}{{ $daySuffix }} of the month</option>
                            @endfor
                        </select>
                    </label>
                    <label>Keep verified backups for
                        <select name="retention_days" required>
                            @foreach([0 => 'Retention disabled', 7 => '7 days', 14 => '14 days', 30 => '30 days', 60 => '60 days', 90 => '90 days', 180 => '180 days', 365 => '365 days'] as $days => $label)
                                <option value="{{ $days }}" @selected($backupSchedule['retention_days'] === $days)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <small>Cleanup is never automatic. The latest verified backup and all pre-restore safety backups are protected.</small>
                    </label>
                </div>
                <div class="form-actions">
                    <button class="button button-outline" type="submit" data-loading-text="Saving…">Save automatic backup settings</button>
                </div>
            </form>
        </section>

        <section class="backup-manual-card">
            <div>
                <h3>Create a manual backup</h3>
                <p>This creates a private, encrypted copy of the current HRIS database and uploaded files.</p>
            </div>
            <form method="POST" action="{{ route('settings.system.backups.store') }}" data-confirm-type="form" data-confirm-title="Create Backup Now?" data-confirm-message="This will create an encrypted backup of the current HRIS database and uploaded files. You can use this backup to restore your records and files if necessary." data-confirm-text="Create Backup">
                @csrf
                <button class="button button-primary" type="submit" data-loading-text="Creating backup…">CREATE BACKUP NOW</button>
            </form>
        </section>

        <section class="backup-section-card">
            <div class="backup-section-heading">
                <div>
                    <h3>Backup history</h3>
                    <p>Review encrypted files, verification results, and available recovery actions.</p>
                </div>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>BACKUP DATE &amp; TIME</th><th>TYPE</th><th>FILE SIZE</th><th>FILE CONTENTS</th><th>ENCRYPTION</th><th>INTEGRITY</th><th>ACTIONS</th></tr>
                    </thead>
                    <tbody>
                        @forelse($databaseBackups as $backup)
                            @php
                                $backupType = match ($backup['source'] ?? null) {
                                    'scheduled' => 'Automatic',
                                    'manual' => 'Manual',
                                    'pre_restore' => 'Pre-Restore Safety Backup',
                                    default => 'Unknown',
                                };
                                $backupDateLabel = isset($backup['created_at'])
                                    ? \Illuminate\Support\Carbon::parse($backup['created_at'])->timezone('Asia/Manila')->format('M j, Y g:i A')
                                    : 'Unavailable';
                                $backupSizeLabel = isset($backup['size_bytes'])
                                    ? number_format($backup['size_bytes'] / 1048576, 2).' MB'
                                    : 'Unavailable';
                            @endphp
                            <tr>
                                <td>{{ $backupDateLabel }}</td>
                                <td>{{ $backupType }}</td>
                                <td>{{ $backupSizeLabel === 'Unavailable' ? '—' : $backupSizeLabel }}</td>
                                <td>
                                    @if(($backup['version'] ?? null) === 1)
                                        <span class="backup-status is-warning">Database only (legacy)</span>
                                    @elseif(!isset($backup['error']))
                                        <span class="backup-status is-success">{{ number_format((int) ($backup['file_count'] ?? 0)) }} uploaded file(s)</span>
                                        <small class="backup-cell-detail">{{ number_format((int) ($backup['file_size_bytes'] ?? 0) / 1048576, 2) }} MB</small>
                                    @else
                                        <span class="backup-status is-muted">Unavailable</span>
                                    @endif
                                </td>
                                <td><span class="backup-status {{ isset($backup['error']) ? 'is-danger' : 'is-success' }}">{{ isset($backup['error']) ? 'Unavailable' : 'Encrypted' }}</span></td>
                                <td>
                                    @if(isset($backup['error']))
                                        <span class="backup-status is-danger">Failed</span>
                                    @elseif($backup['verification_current'])
                                        <span class="backup-status is-success">Verified</span>
                                        <small class="backup-cell-detail">{{ \Illuminate\Support\Carbon::parse($backup['verified_at'])->timezone('Asia/Manila')->format('M j, g:i A') }}</small>
                                    @elseif(!empty($backup['verified_at']))
                                        <span class="backup-status is-warning">Verification expired</span>
                                    @else
                                        <span class="backup-status is-muted">Not verified</span>
                                    @endif
                                </td>
                                <td class="backup-actions-cell">
                                    @if(!isset($backup['error']))
                                        <a class="button button-outline button-small" href="{{ route('settings.system.backups.download', $backup['id']) }}">Download encrypted backup</a>
                                        <form method="POST" action="{{ route('settings.system.backups.verify', $backup['id']) }}" data-confirm-type="question" data-confirm-title="Verify Backup Integrity?" data-confirm-message="This checks the encrypted file, its SHA-256 integrity value, and that its contents can be safely decrypted. It does not change the active database." data-confirm-text="Verify Backup">
                                            @csrf
                                            <button class="button button-outline button-small" type="submit" data-loading-text="Verifying…">Verify backup</button>
                                        </form>
                                        @if($backup['verification_current'])
                                            <button class="button button-outline button-small" type="button"
                                                data-backup-restore
                                                data-restore-url="{{ route('settings.system.backups.restore', $backup['id']) }}"
                                                data-backup-date="{{ \Illuminate\Support\Carbon::parse($backup['created_at'])->timezone('Asia/Manila')->format('M j, Y g:i A') }}"
                                                data-backup-type="{{ $backupType }}"
                                                data-backup-size="{{ number_format($backup['size_bytes'] / 1048576, 2) }} MB"
                                                data-backup-verified="{{ \Illuminate\Support\Carbon::parse($backup['verified_at'])->timezone('Asia/Manila')->format('M j, Y g:i A') }}">Restore</button>
                                        @else
                                            <span class="backup-cell-detail">Verify before restoring</span>
                                        @endif
                                    @else
                                        <span class="backup-cell-detail">Backup information unavailable</span>
                                    @endif
                                    @if(!empty($backup['deletable']))
                                        <form method="POST" action="{{ route('settings.system.backups.delete', $backup['id']) }}"
                                            data-confirm-type="delete"
                                            data-confirm-password="true"
                                            data-confirm-title="Delete this backup?"
                                            data-confirm-message="Permanently delete the {{ $backupType }} backup created on {{ $backupDateLabel }} ({{ $backupSizeLabel }}). This does not affect the active HRIS database and cannot be undone."
                                            data-confirm-text="Delete Backup">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="password" value="">
                                            <button class="button button-outline button-small" type="submit" data-loading-text="Deleting…">Delete Backup</button>
                                        </form>
                                    @elseif(!empty($backup['deletion_protection']))
                                        <span class="backup-cell-detail">{{ $backup['deletion_protection'] }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="empty-note">No backups are available yet. Create a manual backup or verify that the scheduler is running.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <dialog class="backup-restore-dialog" aria-labelledby="backup-restore-title" data-backup-restore-dialog>
            <div class="backup-restore-dialog-heading">
                <div>
                    <h3 id="backup-restore-title">Restore database backup</h3>
                    <p>Restoring replaces records in the active HRIS database and restores files included in a complete backup. Unrelated existing files are preserved; legacy backups contain database records only.</p>
                </div>
                <button class="backup-dialog-close" type="button" aria-label="Close restore dialog" data-backup-restore-close>&times;</button>
            </div>
            <dl class="backup-restore-summary">
                <div><dt>Backup date</dt><dd data-backup-detail="date"></dd></div>
                <div><dt>Backup type</dt><dd data-backup-detail="type"></dd></div>
                <div><dt>File size</dt><dd data-backup-detail="size"></dd></div>
                <div><dt>Integrity verified</dt><dd data-backup-detail="verified"></dd></div>
            </dl>
            <p class="backup-restore-warning">Before restoration, the system creates a safety backup and checks the selected backup again. If restoration fails, it will attempt to recover the current database from that safety backup.</p>
            <form method="POST" action="" class="backup-restore-form" data-backup-restore-form>
                @csrf
                <label>Administrator password
                    <input type="password" name="password" autocomplete="current-password" required>
                </label>
                <label>Type RESTORE to confirm
                    <input name="confirmation" autocomplete="off" pattern="RESTORE" title="Enter RESTORE in capital letters." required>
                </label>
                <div class="backup-restore-dialog-actions">
                    <button class="button button-outline" type="button" data-backup-restore-close>Cancel</button>
                    <button class="button button-primary" type="submit" data-loading-text="Restoring…">Restore database</button>
                </div>
            </form>
        </dialog>

        <section class="backup-section-card backup-retention-section">
            <div class="backup-section-heading">
                <div>
                    <h3>Retention review</h3>
                    <p>
                        @if($backupSchedule['retention_days'] > 0)
                            {{ $backupSchedule['retention_days'] }}-day policy · {{ number_format($backupOverview['retention_eligible_count']) }} expired verified backup(s) eligible for review.
                        @else
                            Retention is disabled. No backups will be removed.
                        @endif
                    </p>
                </div>
            </div>
            <p class="privacy-note">Cleanup is a manual, confirmed action only. Unverified backups, the newest verified backup, and every pre-restore safety backup are protected.</p>
            @if($backupSchedule['retention_days'] > 0 && $backupOverview['retention_eligible_count'] > 0)
                <form method="POST" action="{{ route('settings.system.backups.prune') }}" data-confirm-type="delete" data-confirm-title="Permanently remove expired backups?" data-confirm-message="This permanently removes {{ $backupOverview['retention_eligible_count'] }} expired, previously verified backup(s). The latest verified backup and all pre-restore safety backups will be kept. This action cannot be undone." data-confirm-text="Delete Expired Backups">
                    @csrf
                    <button class="button button-outline" type="submit" data-loading-text="Removing expired backups…">Review and delete expired backups</button>
                </form>
            @endif
        </section>
    </section>
@endsection
