import './bootstrap';
import Alpine from 'alpinejs';
import {
    createIcons, Activity, ArrowRight, ArrowUpDown, Bell, BriefcaseBusiness, Building2,
    CalendarClock, CalendarDays, ChartNoAxesCombined, ChartNoAxesColumnIncreasing, Check,
    ChevronDown, ChevronRight, CircleAlert, CircleCheck, CircleX, ClipboardCheck, Clock3,
    ContactRound, CornerUpLeft, FileCheck2, FileClock, FilePlus2, FileSpreadsheet, FileText, Files, History, Info,
    KeyRound, Landmark, LayoutDashboard, ListChecks, ListFilter, LogOut, Menu, Moon, PanelLeftClose,
    Plus, ReceiptText, Save, Search, Settings2, ShieldCheck, Sun, Trash2, UserRound, UserRoundCheck, UserRoundPen,
    UserRoundPlus, UserRoundX, Users, UsersRound, Wallet,
} from 'lucide';
import Chart from 'chart.js/auto';
import Swal from 'sweetalert2';

window.Alpine = Alpine;
const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
Chart.defaults.font.family = '"Inter Variable", Inter, "Segoe UI", Arial, sans-serif';
Chart.defaults.font.size = 12;
Chart.defaults.font.weight = 400;
Chart.defaults.animation.duration = prefersReducedMotion ? 0 : 850;
Chart.defaults.animation.easing = 'easeOutQuart';

window.applyHrisChartTheme = () => {
    const isDark = document.documentElement.dataset.theme === 'dark';
    const textColor = isDark ? '#cbd5e1' : '#536678';
    const gridColor = isDark ? '#334155' : '#edf1f4';

    Chart.defaults.color = textColor;
    document.querySelectorAll('canvas').forEach((canvas) => {
        const chart = Chart.getChart(canvas);
        if (!chart) return;

        Object.values(chart.options.scales ?? {}).forEach((scale) => {
            if (scale.ticks) scale.ticks.color = textColor;
            if (scale.grid && scale.grid.display !== false) scale.grid.color = gridColor;
        });
        chart.update('none');
    });
};

window.applyHrisChartTheme();

const modalTypes = {
    confirmation: {
        label: 'Confirmation',
        icon: 'question',
        tone: 'info',
        confirmText: 'Confirm',
        confirmTitle: 'Confirm HRIS action?',
        confirmMessage: 'Review the displayed HRIS details before continuing.',
    },
    question: {
        label: 'Question',
        icon: 'question',
        tone: 'info',
        confirmText: 'Continue',
        confirmTitle: 'Continue with this HRIS request?',
        confirmMessage: 'Review the displayed request details before continuing.',
    },
    form: {
        label: 'Save changes',
        icon: 'question',
        tone: 'info',
        confirmText: 'Save Changes',
        confirmTitle: 'Save HRIS changes?',
        confirmMessage: 'Review the entered changes before saving them.',
    },
    delete: {
        label: 'Delete record',
        icon: 'warning',
        tone: 'danger',
        confirmText: 'Delete Record',
        confirmTitle: 'Delete this HRIS record?',
        confirmMessage: 'The selected HRIS record will be permanently deleted.',
    },
    approval: {
        label: 'Approve request',
        icon: 'question',
        tone: 'success',
        confirmText: 'Approve Request',
        confirmTitle: 'Approve this HRIS request?',
        confirmMessage: 'The approval decision will be recorded against the selected request.',
    },
    rejection: {
        label: 'Reject request',
        icon: 'warning',
        tone: 'danger',
        confirmText: 'Reject Request',
        confirmTitle: 'Reject this HRIS request?',
        confirmMessage: 'The rejection decision and its reason will be recorded against the selected request.',
    },
    import: {
        label: 'Confirm import',
        icon: 'question',
        tone: 'info',
        confirmText: 'Confirm Import',
        confirmTitle: 'Confirm employee import?',
        confirmMessage: 'The ready employee records will be imported as summarized in the preview.',
    },
    success: { label: 'Success', icon: 'success', tone: 'success' },
    warning: { label: 'Warning', icon: 'warning', tone: 'warning' },
    error: { label: 'Error', icon: 'error', tone: 'danger' },
    info: { label: 'Information', icon: 'info', tone: 'info' },
};

const isDarkTheme = () => document.documentElement.dataset.theme === 'dark';
const recentToasts = new Map();

const getTypeInfo = (type) => modalTypes[type] ?? modalTypes.info;

const createPopupClasses = (type) => {
    const typeInfo = getTypeInfo(type);

    return {
        popup: 'hris-swal-popup',
        title: 'hris-swal-title',
        htmlContainer: 'hris-swal-message',
        confirmButton: `hris-swal-button ${typeInfo.tone === 'danger' ? 'hris-swal-button-danger' : 'hris-swal-button-primary'}`,
        cancelButton: 'hris-swal-button hris-swal-button-cancel',
        actions: 'hris-swal-actions',
    };
};

const showHrisModal = async (options = {}, confirmation = false) => {
    const type = modalTypes[options.type] ? options.type : 'confirmation';
    const typeInfo = getTypeInfo(type);
    const result = await Swal.fire({
        position: 'center',
        titleText: options.title ?? (confirmation ? typeInfo.confirmTitle : typeInfo.label),
        text: options.message ?? (confirmation ? typeInfo.confirmMessage : ''),
        icon: options.icon || typeInfo.icon,
        showCancelButton: confirmation,
        confirmButtonText: options.confirmText ?? (confirmation ? typeInfo.confirmText : 'Close'),
        cancelButtonText: options.cancelText ?? 'Cancel',
        input: options.input,
        inputAttributes: options.inputAttributes,
        inputPlaceholder: options.inputPlaceholder,
        inputValidator: options.inputValidator,
        reverseButtons: confirmation,
        focusCancel: confirmation,
        allowOutsideClick: !confirmation,
        buttonsStyling: false,
        customClass: createPopupClasses(type),
        background: isDarkTheme() ? '#1e293b' : '#ffffff',
        color: isDarkTheme() ? '#e2e8f0' : '#1e293b',
    });

    return options.input ? result : result.isConfirmed;
};

const notificationModal = Swal.mixin({
    toast: false,
    position: 'center',
    showConfirmButton: true,
    confirmButtonText: 'Close',
    showCloseButton: true,
    timerProgressBar: true,
    buttonsStyling: false,
    customClass: {
        popup: 'hris-swal-notification',
        title: 'hris-swal-title',
        htmlContainer: 'hris-swal-message',
        confirmButton: 'hris-swal-button hris-swal-button-primary',
        actions: 'hris-swal-actions',
    },
});

window.HrisModal = {
    confirm: (options) => showHrisModal(options, true),
    show: (options) => showHrisModal(options, false),
};

window.hrisNotify = (type, title, message) => {
    const notificationType = modalTypes[type] ? type : 'info';
    const key = `${notificationType}\u0000${title}\u0000${message}`;
    if (recentToasts.has(key)) return;

    recentToasts.set(key, true);
    window.setTimeout(() => recentToasts.delete(key), 1500);

    const isPersistent = notificationType === 'error';
    notificationModal.fire({
        icon: getTypeInfo(notificationType).icon,
        titleText: String(title || getTypeInfo(notificationType).label),
        text: String(message || ''),
        timer: isPersistent ? undefined : notificationType === 'warning' ? 8000 : 5000,
        timerProgressBar: !isPersistent,
        background: isDarkTheme() ? '#1e293b' : '#ffffff',
        color: isDarkTheme() ? '#e2e8f0' : '#1e293b',
    });
};

window.HrisAlerts = {
    success: (title, message = '') => window.hrisNotify('success', title, message),
    error: (title, message = '') => window.hrisNotify('error', title, message),
    warning: (title, message = '') => window.hrisNotify('warning', title, message),
    info: (title, message = '') => window.hrisNotify('info', title, message),
    question: (title, message = '') => window.hrisNotify('question', title, message),
    toast: (type, title, message = '') => window.hrisNotify(type, title, message),
    confirm: (options = {}) => window.HrisModal.confirm(options),
    confirmDelete: (options = {}) => window.HrisModal.confirm({
        ...options,
        type: 'delete',
        confirmText: options.confirmText ?? 'Delete Record',
    }),
    confirmApproval: (options = {}) => window.HrisModal.confirm({
        ...options,
        type: 'approval',
        confirmText: options.confirmText ?? 'Approve Request',
    }),
    confirmRejection: (options = {}) => window.HrisModal.confirm({
        ...options,
        type: 'rejection',
        confirmText: options.confirmText ?? 'Reject Request',
    }),
    loading: (title = 'Updating HRIS records', message = 'Please wait while the HRIS records are updated.') => {
        return Swal.fire({
            position: 'center',
            titleText: title,
            text: message,
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false,
            buttonsStyling: false,
            customClass: createPopupClasses('info'),
            background: isDarkTheme() ? '#1e293b' : '#ffffff',
            color: isDarkTheme() ? '#e2e8f0' : '#1e293b',
            didOpen: () => Swal.showLoading(),
        });
    },
    closeLoading: () => Swal.close(),
};

const flashStack = document.querySelector('[data-hris-flash]');
if (flashStack) {
    const notices = [...flashStack.querySelectorAll('.hris-notice')].map((notice) => {
        const copy = notice.querySelector('.hris-notice-copy');
        const type = ['success', 'warning', 'error'].find((name) => notice.classList.contains(`hris-notice-${name}`)) || 'info';
        const title = copy?.querySelector('strong')?.textContent?.trim() || getTypeInfo(type).label;
        const message = [
            copy?.querySelector('p')?.textContent?.trim(),
            ...[...(copy?.querySelectorAll('li') ?? [])].map((item) => item.textContent?.trim()),
        ].filter(Boolean).join('\n');

        return { type, title, message };
    });

    if (notices.length) {
        const type = notices.find((notice) => notice.type === 'error')?.type
            || notices.find((notice) => notice.type === 'warning')?.type
            || notices[0].type;
        const hasValidationErrors = flashStack.querySelector('.hris-notice-copy ul');
        const title = notices.length === 1 && !hasValidationErrors
            ? notices[0].message || notices[0].title
            : notices.length === 1 ? notices[0].title : '';
        const message = notices.length === 1 && title === notices[0].message
            ? ''
            : notices.map((notice) => notice.message || notice.title).filter(Boolean).join('\n');

        if (notices.length === 1 && (type === 'success' || type === 'info')) {
            window.hrisNotify(type, notices[0].message || notices[0].title, '');
        } else {
            window.HrisModal.show({ type, title, message });
        }
        flashStack.remove();
    }
}

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) return;
    event.target.closest('[data-dismiss-notice]')?.closest('.hris-notice')?.remove();
});

document.addEventListener('submit', (event) => {
    if (event.defaultPrevented || !(event.target instanceof HTMLFormElement)) return;

    const form = event.target;
    if (form.method.toUpperCase() === 'GET') return;

    const submitter = event.submitter;
    const confirmSource = submitter?.hasAttribute('data-confirm-title') ? submitter : form;
    const confirmTitle = confirmSource.dataset.confirmTitle;

    if (confirmTitle && form.dataset.hrisConfirmed !== 'true') {
        event.preventDefault();
        if (form.dataset.hrisConfirmPending === 'true' || form.dataset.hrisSubmitting === 'true') return;

        const statusChoice = form.querySelector('[data-confirm-status]');
        let message = confirmSource.dataset.confirmMessage
            || `Review the details for “${confirmTitle.replace(/[?]+$/, '').trim()}” before continuing.`;
        let title = confirmTitle;
        let type = confirmSource.dataset.confirmType || 'form';
        let confirmText = confirmSource.dataset.confirmText
            || modalTypes[type]?.confirmText
            || 'Continue';
        const requiresPassword = confirmSource.dataset.confirmPassword === 'true';

        if (statusChoice?.value === 'Approved') {
            title = 'Approve Attendance Exception?';
            message = 'Confirm that this attendance exception should be approved for HR review.';
            type = 'approval';
            confirmText = 'Approve Exception';
        } else if (statusChoice?.value === 'Rejected') {
            title = 'Reject Attendance Exception?';
            message = 'Confirm that this attendance exception should be rejected.';
            type = 'rejection';
            confirmText = 'Reject Exception';
        } else if (submitter?.value === 'endorse'
            && form.querySelector('[name="recommendation"]')?.value === 'For disapproval') {
            title = 'Recommend Disapproval of Leave Application?';
            message = 'Submit a recommendation to disapprove this leave application. The authorized final reviewer will make the separate final decision.';
            type = 'rejection';
            confirmText = 'Submit Recommendation';
        }

        form.dataset.hrisConfirmPending = 'true';
        window.HrisModal.confirm({
            type,
            title,
            message,
            confirmText,
            cancelText: confirmSource.dataset.cancelText || 'Cancel',
            ...(requiresPassword ? {
                input: 'password',
                inputAttributes: { autocomplete: 'current-password' },
                inputPlaceholder: 'Current administrator password',
                inputValidator: (value) => value ? undefined : 'Enter your current administrator password.',
            } : {}),
        }).then((confirmed) => {
            delete form.dataset.hrisConfirmPending;
            const isConfirmed = requiresPassword ? confirmed.isConfirmed : confirmed;
            if (!isConfirmed) return;

            if (requiresPassword) {
                const passwordField = form.querySelector('input[name="password"]');
                if (!(passwordField instanceof HTMLInputElement) || typeof confirmed.value !== 'string') {
                    window.hrisNotify(
                        'error',
                        'Backup deletion could not be confirmed',
                        'The password confirmation was unavailable. The backup was not deleted.'
                    );
                    return;
                }
                passwordField.value = confirmed.value;
            }

            form.dataset.hrisConfirmed = 'true';
            if (submitter) form.requestSubmit(submitter);
            else form.requestSubmit();
        }).catch((error) => {
            delete form.dataset.hrisConfirmPending;
            const actionLabel = confirmTitle.replace(/[?]+$/, '').trim();
            window.hrisNotify(
                'error',
                `${actionLabel} could not be confirmed`,
                'The form was not submitted. Please try again.'
            );
        });

        return;
    }

    if (form.dataset.hrisConfirmed === 'true') delete form.dataset.hrisConfirmed;
    if (form.dataset.hrisSubmitting === 'true') {
        event.preventDefault();
        return;
    }

    form.dataset.hrisSubmitting = 'true';
    form.setAttribute('aria-busy', 'true');
    form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]').forEach((button) => {
        const loadingText = button === submitter ? button.dataset.loadingText : null;
        if (button === submitter && button instanceof HTMLButtonElement && !button.querySelector('[x-text]')) {
            button.textContent = loadingText || 'Processing…';
        }
        button.disabled = true;
    });
});

const backupScheduleForm = document.querySelector('[data-backup-schedule-form]');
if (backupScheduleForm) {
    const frequencySelect = backupScheduleForm.querySelector('[data-backup-frequency]');
    const frequencyControls = [...backupScheduleForm.querySelectorAll('[data-backup-frequency-control]')];

    const updateFrequencyControls = () => {
        frequencyControls.forEach((control) => {
            control.hidden = control.dataset.backupFrequencyControl !== frequencySelect?.value;
        });
    };

    frequencySelect?.addEventListener('change', updateFrequencyControls);
    updateFrequencyControls();
}

const backupRestoreDialog = document.querySelector('[data-backup-restore-dialog]');
if (backupRestoreDialog instanceof HTMLDialogElement) {
    const restoreForm = backupRestoreDialog.querySelector('[data-backup-restore-form]');

    document.addEventListener('click', (event) => {
        if (!(event.target instanceof Element)) return;

        const restoreButton = event.target.closest('[data-backup-restore]');
        if (restoreButton instanceof HTMLButtonElement && restoreForm instanceof HTMLFormElement) {
            restoreForm.action = restoreButton.dataset.restoreUrl ?? '';
            ['date', 'type', 'size', 'verified'].forEach((detail) => {
                const element = backupRestoreDialog.querySelector(`[data-backup-detail="${detail}"]`);
                if (element) element.textContent = restoreButton.dataset[`backup${detail[0].toUpperCase()}${detail.slice(1)}`] ?? '';
            });
            backupRestoreDialog.showModal();
            restoreForm.querySelector('[name="password"]')?.focus();
            return;
        }

        if (event.target.closest('[data-backup-restore-close]')) {
            backupRestoreDialog.close();
        }
    });

    backupRestoreDialog.addEventListener('click', (event) => {
        if (event.target === backupRestoreDialog) backupRestoreDialog.close();
    });

    backupRestoreDialog.addEventListener('close', () => {
        if (restoreForm instanceof HTMLFormElement) {
            restoreForm.reset();
            restoreForm.removeAttribute('action');
        }
    });
}

const otpVerificationForms = document.querySelectorAll('[data-email-verification-form], [data-mfa-verification-form]');
otpVerificationForms.forEach((emailVerificationForm) => {
    const otpInputs = [...emailVerificationForm.querySelectorAll('[data-otp-digit]')];
    const codeInput = emailVerificationForm.querySelector('[data-otp-code]');
    const otpGroup = emailVerificationForm.querySelector('[data-otp-inputs]');
    const fallbackLabel = emailVerificationForm.querySelector('[data-otp-fallback-label]');
    const clientError = emailVerificationForm.querySelector('[data-otp-client-error]');
    const recoveryToggle = emailVerificationForm.querySelector('[data-otp-recovery-toggle]');

    if (otpInputs.length === 6 && codeInput instanceof HTMLInputElement && otpGroup) {
        codeInput.type = 'hidden';
        codeInput.required = false;
        codeInput.removeAttribute('pattern');
        if (fallbackLabel) fallbackLabel.hidden = true;
        otpGroup.hidden = false;
        if (recoveryToggle instanceof HTMLButtonElement) {
            recoveryToggle.hidden = false;
            recoveryToggle.addEventListener('click', () => {
                const recoveryMode = !otpGroup.hidden;
                otpGroup.hidden = recoveryMode;
                codeInput.type = recoveryMode ? 'text' : 'hidden';
                codeInput.required = recoveryMode;
                codeInput.maxLength = recoveryMode ? 255 : 6;
                codeInput.value = '';
                if (fallbackLabel) fallbackLabel.hidden = !recoveryMode;
                recoveryToggle.setAttribute('aria-pressed', String(recoveryMode));
                recoveryToggle.textContent = recoveryMode
                    ? 'Use a verification code instead'
                    : 'Use a recovery code instead';
                otpInputs.forEach((input) => {
                    input.value = '';
                });
                if (clientError) {
                    clientError.hidden = true;
                    clientError.textContent = '';
                }
                if (recoveryMode) codeInput.focus();
                else otpInputs[0].focus();
            });
        }

        const syncCode = () => {
            codeInput.value = otpInputs.map((input) => input.value).join('');
            if (clientError) {
                clientError.hidden = true;
                clientError.textContent = '';
            }
        };

        const fillCode = (value) => {
            const digits = value.replace(/\D/g, '').slice(0, 6);
            otpInputs.forEach((input, index) => {
                input.value = digits[index] ?? '';
            });
            syncCode();
            otpInputs[Math.min(digits.length, otpInputs.length - 1)].focus();
        };

        otpInputs.forEach((input, index) => {
            input.addEventListener('input', () => {
                const digits = input.value.replace(/\D/g, '');
                if (digits.length > 1) {
                    fillCode(digits);
                    return;
                }

                input.value = digits.slice(0, 1);
                syncCode();
                if (input.value && otpInputs[index + 1]) otpInputs[index + 1].focus();
            });

            input.addEventListener('paste', (event) => {
                const pasted = event.clipboardData?.getData('text') ?? '';
                const digits = pasted.replace(/\D/g, '').slice(0, 6);
                if (!digits) return;

                event.preventDefault();
                fillCode(digits);
            });

            input.addEventListener('keydown', (event) => {
                if (event.key === 'Backspace' && !input.value && index > 0) {
                    event.preventDefault();
                    otpInputs[index - 1].value = '';
                    otpInputs[index - 1].focus();
                    syncCode();
                    return;
                }

                if (event.key === 'ArrowLeft' && index > 0) {
                    event.preventDefault();
                    otpInputs[index - 1].focus();
                } else if (event.key === 'ArrowRight' && index < otpInputs.length - 1) {
                    event.preventDefault();
                    otpInputs[index + 1].focus();
                } else if (event.key.length === 1
                    && !/^\d$/.test(event.key)
                    && !event.ctrlKey
                    && !event.metaKey
                    && !event.altKey) {
                    event.preventDefault();
                }
            });
        });

        emailVerificationForm.addEventListener('submit', (event) => {
            if (otpGroup.hidden && recoveryToggle instanceof HTMLButtonElement) {
                if (codeInput.value.trim()) return;

                event.preventDefault();
                if (clientError) {
                    clientError.textContent = 'Enter a recovery code.';
                    clientError.hidden = false;
                }
                codeInput.focus();
                return;
            }

            syncCode();
            if (/^\d{6}$/.test(codeInput.value)) return;

            event.preventDefault();
            if (clientError) {
                clientError.textContent = 'Enter all six digits of the verification code.';
                clientError.hidden = false;
            }
            otpInputs.find((input) => !input.value)?.focus();
        }, true);

        if (recoveryToggle instanceof HTMLButtonElement) otpInputs[0].focus();
    }
});

const emailOtpResendForm = document.querySelector('[data-email-otp-resend]');
if (emailOtpResendForm) {
    const resendButton = emailOtpResendForm.querySelector('[data-resend-button]');
    const countdown = emailOtpResendForm.querySelector('[data-resend-countdown]');
    let remaining = Number.parseInt(emailOtpResendForm.dataset.cooldownSeconds ?? '0', 10);
    remaining = Number.isFinite(remaining) ? Math.max(0, remaining) : 0;

    if (resendButton instanceof HTMLButtonElement && countdown) {
        const renderCountdown = () => {
            resendButton.disabled = remaining > 0;
            if (emailOtpResendForm.dataset.compactCountdown === 'true') {
                countdown.textContent = remaining > 60
                    ? `${Math.floor(remaining / 60)} min ${remaining % 60} sec.`
                    : remaining > 0
                        ? `${remaining} sec.`
                        : 'available now';
                return;
            }

            if (remaining > 0) {
                const minutes = Math.floor(remaining / 60).toString().padStart(2, '0');
                const seconds = (remaining % 60).toString().padStart(2, '0');
                countdown.textContent = `You can resend a code in ${minutes}:${seconds}.`;
            } else {
                countdown.textContent = 'You can request a new code now.';
            }
        };

        renderCountdown();
        if (remaining > 0) {
            const timer = window.setInterval(() => {
                remaining = Math.max(0, remaining - 1);
                renderCountdown();
                if (remaining === 0) window.clearInterval(timer);
            }, 1000);
        }
    }
}

window.publicNavigation = () => ({
    menuOpen: false,
    activeSection: 'home',
    init() {
        if (!('IntersectionObserver' in window)) return;

        const observer = new IntersectionObserver((entries) => {
            const visibleSection = entries
                .filter((entry) => entry.isIntersecting)
                .sort((a, b) => Math.abs(a.boundingClientRect.top - 120) - Math.abs(b.boundingClientRect.top - 120))[0];

            if (visibleSection) this.activeSection = visibleSection.target.id;
        }, { rootMargin: '-120px 0px -65% 0px', threshold: 0 });

        document.querySelectorAll('.public-body main section[id]').forEach((section) => observer.observe(section));
    },
});

window.hrisWorkflow = () => ({
    activeStep: 0,
    steps: [
        {
            title: 'Secure Account Access',
            role: 'Employees and authorized municipal personnel',
            action: 'Sign in using a registered username or email address and password. The HRIS verifies credentials, account status, and assigned permissions.',
            next: 'Users enter only the system areas permitted for their account role.',
        },
        {
            title: 'Employee Information Management',
            role: 'HRMO and authorized administrators; employees for their own permitted information',
            action: 'Authorized personnel manage employee profiles, employment details, department assignments, and personnel records. Employees can view and update permitted personal information.',
            next: 'Employees with a linked employee record can use available services, including submitting a leave application.',
        },
        {
            title: 'Leave Application Submission',
            role: 'Any eligible user with a linked employee record',
            action: 'Complete the leave application, provide the required information, attach applicable supporting documents, and submit the request.',
            next: 'Submitted applications enter HRMO verification first. Drafts remain drafts until submitted.',
        },
        {
            title: 'HRMO Verification and Processing',
            role: 'Admin / HRMO or a separately assigned alternate HR reviewer when required',
            action: 'Verify eligibility, applicable leave credits, working days, and supporting documents; record certification or return the application. HRMO certification is not final approval.',
            next: 'After verification, the application is routed for Office Head review. Required alternate reviewers are explicitly assigned.',
        },
        {
            title: 'Office Head Review',
            role: 'Assigned Office Head or an authorized alternate when the Office Head is unavailable',
            action: 'Review the department application and endorse it for a decision or return it for correction. The assigned Office Head cannot review their own application.',
            next: 'The Mayor makes the separate final decision. A Mayor’s personal application requires an explicitly designated authorized final approver.',
        },
        {
            title: 'Attendance and Leave Monitoring',
            role: 'Employees and authorized municipal personnel',
            action: 'Employees use GPS checks at configured workplaces to record attendance. Authorized HRMO personnel monitor records, process permitted corrections, and manage leave credits.',
            next: 'Configured workweeks and holidays inform applicable personnel processes; monthly leave accrual is managed by the system.',
        },
        {
            title: 'Reports and Administrative Management',
            role: 'Authorized administrators, HRMO, and other permitted municipal roles',
            action: 'Review available employee, attendance, and leave reports. Admin / HRMO personnel manage organization records, accounts, notifications, and system settings within their permissions.',
            next: 'Access to reports and administrative functions follows each account’s designated role permissions.',
        },
    ],
    selectStep(index) {
        if (index >= 0 && index < this.steps.length) this.activeStep = index;
    },
    previousStep() {
        this.selectStep(this.activeStep - 1);
    },
    nextStep() {
        this.selectStep(this.activeStep + 1);
    },
});

createIcons({
    icons: {
        Activity, ArrowRight, ArrowUpDown, Bell, BriefcaseBusiness, Building2, CalendarDays,
        ChartNoAxesCombined, ChartNoAxesColumnIncreasing, Check, ChevronDown, ChevronRight,
        CalendarClock, CircleAlert, CircleCheck, CircleX, ClipboardCheck, Clock3,
        ContactRound, CornerUpLeft, FileCheck2, FileClock, FilePlus2, FileSpreadsheet, FileText, Files, History, Info,
        KeyRound, Landmark, LayoutDashboard, ListChecks, ListFilter, LogOut, Menu, Moon, PanelLeftClose,
        Plus, ReceiptText, Save, Search, Settings2, ShieldCheck, Sun, Trash2, UserRound, UserRoundCheck, UserRoundPen,
        UserRoundPlus, UserRoundX, Users, UsersRound, Wallet,
    },
});

const themeToggle = document.querySelector('[data-theme-toggle]');

if (themeToggle) {
    const updateThemeControl = () => {
        const isDark = document.documentElement.dataset.theme === 'dark';
        themeToggle.setAttribute('aria-pressed', String(isDark));
        themeToggle.setAttribute('aria-label', isDark ? 'Switch to light mode' : 'Switch to dark mode');
        themeToggle.querySelector('span').textContent = isDark ? 'Light mode' : 'Dark mode';
    };

    updateThemeControl();
    themeToggle.addEventListener('click', () => {
        const nextTheme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
        document.documentElement.dataset.theme = nextTheme;
        localStorage.setItem('hris-theme', nextTheme);
        updateThemeControl();
        window.applyHrisChartTheme();
    });
}

window.gpsAttendance = (timeInUrl, timeOutUrl) => ({
    busy: false,
    message: '',
    async submit(action) {
        if (!navigator.geolocation) {
            this.message = 'Unable to retrieve your current location. Please try again.';
            return;
        }
        this.busy = true;
        this.message = 'Retrieving your verified location…';
        navigator.geolocation.getCurrentPosition(async (position) => {
            try {
                const response = await fetch(action === 'time-in' ? timeInUrl : timeOutUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: new URLSearchParams({
                        latitude: String(position.coords.latitude),
                        longitude: String(position.coords.longitude),
                        accuracy_meters: String(position.coords.accuracy),
                    }),
                });
                const contentType = response.headers.get('content-type') || '';
                if (response.ok) {
                    window.location.reload();
                    return;
                }
                const result = contentType.includes('application/json')
                    ? await response.json()
                    : null;
                this.message = Object.values(result?.errors ?? {})[0]?.[0]
                    ?? 'Unable to record attendance. Please try again.';
            } catch (error) {
                this.message = 'Unable to retrieve your current location. Please try again.';
            } finally {
                this.busy = false;
            }
        }, (error) => {
            this.busy = false;
            this.message = error.code === error.PERMISSION_DENIED
                ? 'Location access is required to record your attendance. Please enable location services and allow location access.'
                : 'Unable to retrieve your current location. Please try again.';
        }, {
            enableHighAccuracy: true,
            timeout: 15000,
            maximumAge: 0,
        });
    },
});

window.workplaceMapPicker = (options) => {
    let L;
    let map;
    let marker;
    let geofence;

    return {
        searchUrl: options.searchUrl,
        reverseUrl: options.reverseUrl,
        latitude: options.latitude ?? '',
        longitude: options.longitude ?? '',
        address: options.address ?? '',
        radius: Number(options.radius ?? 100),
        searchTerm: '',
        searchResults: [],
        busy: false,
        message: '',
        async init() {
            try {
                const [leafletModule] = await Promise.all([
                    import('leaflet'),
                    import('leaflet/dist/leaflet.css'),
                ]);
                L = leafletModule.default;
                map = L.map(this.$refs.map).setView(
                    this.hasCoordinates() ? [Number(this.latitude), Number(this.longitude)] : [18.2, 121.65],
                    this.hasCoordinates() ? 17 : 12,
                );
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
                }).addTo(map);
                map.on('click', (event) => this.updatePosition(event.latlng.lat, event.latlng.lng));
                if (this.hasCoordinates()) this.setMarker(Number(this.latitude), Number(this.longitude));
                new ResizeObserver(() => this.invalidateMap()).observe(this.$refs.map);
            } catch {
                this.message = 'The map could not be loaded. Check your connection and try again.';
            }
        },
        hasCoordinates() {
            return this.latitude !== '' && this.longitude !== '';
        },
        invalidateMap() {
            map?.invalidateSize();
        },
        setMarker(latitude, longitude) {
            const point = [latitude, longitude];
            if (!marker) {
                marker = L.marker(point, {
                    draggable: true,
                    icon: L.divIcon({
                        className: 'workplace-map-marker',
                        html: '<span></span>',
                        iconSize: [22, 22],
                        iconAnchor: [11, 11],
                    }),
                }).addTo(map);
                marker.on('dragend', (event) => {
                    const position = event.target.getLatLng();
                    this.updatePosition(position.lat, position.lng);
                });
            } else {
                marker.setLatLng(point);
            }

            if (!geofence) {
                geofence = L.circle(point, {
                    radius: this.radius,
                    color: '#17689c',
                    weight: 2,
                    fillColor: '#3b82f6',
                    fillOpacity: 0.12,
                }).addTo(map);
            } else {
                geofence.setLatLng(point);
                geofence.setRadius(this.radius);
            }
        },
        async updatePosition(latitude, longitude, reverse = true) {
            this.latitude = Number(latitude).toFixed(7);
            this.longitude = Number(longitude).toFixed(7);
            this.setMarker(Number(this.latitude), Number(this.longitude));
            map.setView([Number(this.latitude), Number(this.longitude)], Math.max(map.getZoom(), 17));
            this.message = '';
            if (reverse) await this.reverseGeocode();
        },
        updateRadius() {
            if (geofence) geofence.setRadius(Number(this.radius));
        },
        async search() {
            const query = this.searchTerm.trim();
            if (!query) {
                this.message = 'Enter a workplace name or address to search.';
                this.searchResults = [];
                return;
            }
            this.busy = true;
            this.message = 'Searching OpenStreetMap…';
            this.searchResults = [];
            try {
                const response = await fetch(`${this.searchUrl}?q=${encodeURIComponent(query)}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                const results = await response.json();
                if (!response.ok) throw new Error(results.message || 'Location search is temporarily unavailable.');
                this.searchResults = results;
                this.message = results.length ? '' : 'No matching places found. Try a more specific name or address.';
            } catch (error) {
                this.message = error.message || 'Location search is temporarily unavailable.';
            } finally {
                this.busy = false;
            }
        },
        selectResult(result) {
            this.searchResults = [];
            this.searchTerm = result.display_name;
            this.address = result.display_name.slice(0, 255);
            this.updatePosition(result.latitude, result.longitude, false);
        },
        async reverseGeocode() {
            try {
                const params = new URLSearchParams({ latitude: this.latitude, longitude: this.longitude });
                const response = await fetch(`${this.reverseUrl}?${params}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                const result = await response.json();
                if (response.ok && result.display_name) {
                    this.address = result.display_name.slice(0, 255);
                    this.searchTerm = result.display_name;
                }
            } catch {
                this.message = 'Coordinates were updated, but the address could not be retrieved.';
            }
        },
        useCurrentLocation() {
            this.message = '';
            if (!navigator.geolocation) {
                this.message = 'Location services are not available in this browser.';
                return;
            }
            this.busy = true;
            navigator.geolocation.getCurrentPosition(
                async (position) => {
                    await this.updatePosition(position.coords.latitude, position.coords.longitude);
                    this.busy = false;
                },
                (error) => {
                    this.busy = false;
                    this.message = error.code === error.PERMISSION_DENIED
                        ? 'Location access was denied. Allow location access in your browser and try again.'
                        : 'Unable to retrieve your current location. Please try again.';
                },
                { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 },
            );
        },
    };
};

window.employeePicker = (options) => ({
    searchUrl: options.searchUrl,
    inputId: options.inputId,
    filters: options.filters ?? {},
    includeEmployeeId: options.includeEmployeeId ? String(options.includeEmployeeId) : '',
    targetUserId: options.targetUserId ? String(options.targetUserId) : '',
    required: Boolean(options.required),
    selected: options.selected ?? null,
    results: [],
    searchTerm: '',
    page: 1,
    hasMore: false,
    hasLoaded: false,
    loading: false,
    error: '',
    isOpen: false,
    activeIndex: -1,
    requestId: 0,
    searchTimer: null,
    init() {
        this.searchTerm = this.selected?.label ?? '';
        if (this.selected) {
            this.$nextTick(() => this.$dispatch('employee-picked', this.selected));
        }
    },
    async open() {
        this.isOpen = true;
        if (this.selected && !this.hasLoaded) {
            this.results = [this.selected];
            this.hasLoaded = true;
            this.activeIndex = 0;
            return;
        }
        if (!this.hasLoaded) await this.search();
    },
    handleInput() {
        if (this.selected) {
            this.selected = null;
            this.$dispatch('employee-picked', null);
        }
        this.$refs.search.setCustomValidity('');
        this.requestId += 1;
        this.loading = false;
        window.clearTimeout(this.searchTimer);
        this.results = [];
        this.page = 1;
        this.hasMore = false;
        this.activeIndex = -1;
        this.error = '';
        this.isOpen = true;
        this.searchTimer = window.setTimeout(() => this.search(), 250);
    },
    async search(append = false) {
        const requestId = ++this.requestId;
        const params = new URLSearchParams({
            q: this.searchTerm.trim(),
            page: String(this.page),
        });
        Object.entries(this.filters).forEach(([key, value]) => {
            if (value !== null && value !== undefined && value !== '' && value !== false) {
                params.set(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
            }
        });
        if (this.includeEmployeeId) params.set('include_employee_id', this.includeEmployeeId);
        if (this.targetUserId) params.set('target_user_id', this.targetUserId);

        this.loading = true;
        this.error = '';
        try {
            const response = await fetch(`${this.searchUrl}?${params}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'Unable to search employees.');
            if (requestId !== this.requestId) return;

            const employees = append ? [...this.results, ...result.results] : result.results;
            this.results = [...new Map(employees.map((employee) => [String(employee.id), employee])).values()];
            this.hasMore = result.has_more;
            this.hasLoaded = true;
            this.activeIndex = this.results.length ? 0 : -1;
        } catch (error) {
            if (requestId !== this.requestId) return;
            this.error = error.message || 'Unable to search employees.';
            this.results = [];
            this.hasMore = false;
        } finally {
            if (requestId === this.requestId) this.loading = false;
        }
    },
    loadMore() {
        if (this.loading || !this.hasMore) return;
        this.page += 1;
        this.search(true);
    },
    choose(employee) {
        this.selected = employee;
        this.searchTerm = employee.label;
        this.results = [employee];
        this.hasMore = false;
        this.hasLoaded = true;
        this.isOpen = false;
        this.activeIndex = -1;
        this.$dispatch('employee-picked', employee);
    },
    clearSelection() {
        this.selected = null;
        this.searchTerm = '';
        this.results = [];
        this.page = 1;
        this.hasMore = false;
        this.hasLoaded = false;
        this.isOpen = false;
        this.activeIndex = -1;
        this.$dispatch('employee-picked', null);
        this.$nextTick(() => this.$refs.search.focus());
    },
    moveActive(direction) {
        if (!this.isOpen) {
            this.open();
            return;
        }
        if (!this.results.length) return;
        this.activeIndex = Math.max(0, Math.min(this.results.length - 1, this.activeIndex + direction));
        this.$nextTick(() => document.getElementById(this.optionId(this.results[this.activeIndex]))?.scrollIntoView({ block: 'nearest' }));
    },
    handleEnter(event) {
        if (!this.isOpen || this.activeIndex < 0 || !this.results[this.activeIndex]) return;
        event.preventDefault();
        this.choose(this.results[this.activeIndex]);
    },
    optionId(employee) {
        return `${this.inputId}-option-${employee.id}`;
    },
    activeOptionId() {
        return this.activeIndex >= 0 && this.results[this.activeIndex]
            ? this.optionId(this.results[this.activeIndex])
            : null;
    },
    validateBeforeSubmit(event) {
        if (this.required && !this.$refs.search.disabled && !this.selected) {
            event.preventDefault();
            this.isOpen = true;
            this.$refs.search.setCustomValidity('Choose an employee from the search results.');
            this.$refs.search.reportValidity();
            return;
        }
        this.$refs.search.setCustomValidity('');
    },
});

window.workplaceAssignments = (options) => ({
    activeTab: options.activeTab,
    departmentEmployees: options.departmentEmployees,
    departmentPreviewUrl: options.departmentPreviewUrl,
    visibleEmployeeIds: options.visibleEmployeeIds.map(String),
    selectedEmployeeIds: [],
    selectedDepartment: options.selectedDepartment ? String(options.selectedDepartment) : '',
    selectedEffectiveDate: options.selectedEffectiveDate,
    previewBusy: false,
    previewError: '',
    previewRequestId: 0,
    selectedEmployee: options.selectedEmployee ? String(options.selectedEmployee.id) : '',
    selectedEmployeeDetails: options.selectedEmployee ?? null,
    async init() {
        if (this.selectedDepartment) await this.refreshDepartmentRoster();
    },
    departmentRoster() {
        return this.departmentEmployees[this.selectedDepartment] ?? [];
    },
    individualOverrideCount() {
        return this.departmentRoster().filter((employee) => ['individual', 'bulk'].includes(employee.assignment_type)).length;
    },
    setSelectedEmployee(employee) {
        this.selectedEmployee = employee ? String(employee.id) : '';
        this.selectedEmployeeDetails = employee;
    },
    async refreshDepartmentRoster() {
        const requestId = ++this.previewRequestId;
        if (!this.selectedDepartment || !this.selectedEffectiveDate) {
            this.departmentEmployees = { ...this.departmentEmployees, [this.selectedDepartment]: [] };
            this.previewBusy = false;
            this.previewError = '';
            return;
        }
        this.previewBusy = true;
        this.previewError = '';
        try {
            const query = new URLSearchParams({
                department_id: this.selectedDepartment,
                effective_from: this.selectedEffectiveDate,
            });
            const response = await fetch(`${this.departmentPreviewUrl}?${query}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'Unable to load affected employees.');
            if (requestId !== this.previewRequestId) return;
            this.departmentEmployees = {
                ...this.departmentEmployees,
                [this.selectedDepartment]: result.employees,
            };
        } catch (error) {
            if (requestId !== this.previewRequestId) return;
            this.previewError = error.message || 'Unable to load affected employees.';
        } finally {
            if (requestId === this.previewRequestId) this.previewBusy = false;
        }
    },
    selectVisibleEmployees(event) {
        const visible = new Set(this.visibleEmployeeIds);
        this.selectedEmployeeIds = event.target.checked
            ? [...new Set([...this.selectedEmployeeIds, ...this.visibleEmployeeIds])]
            : this.selectedEmployeeIds.filter((id) => !visible.has(id));
    },
    async confirmDepartmentAssignment(event) {
        const roster = this.departmentRoster();
        if (this.previewBusy || this.previewError) {
            window.hrisNotify(
                'error',
                'Department workplace assignment unavailable',
                this.previewError || 'Wait for the affected employee list to finish loading before saving the department workplace assignment.'
            );
            return;
        }
        if (!roster.length) {
            window.hrisNotify('warning', 'No employees to update', 'There are no active employees in the selected department.');
            return;
        }
        const form = event.currentTarget;
        if (form.dataset.hrisSubmitting === 'true') return;
        const replaced = form.querySelector('[name="replace_individual_assignments"]')?.checked
            ? this.individualOverrideCount()
            : 0;
        let confirmed;
        try {
            confirmed = await window.HrisModal.confirm({
                type: 'form',
                title: 'Apply Department Workplace?',
                message: `This will assign the selected workplace to ${roster.length} employees.${replaced ? ` It will replace ${replaced} individual assignments.` : ''}`,
                confirmText: 'Apply Assignment',
            });
        } catch (error) {
            window.hrisNotify(
                'error',
                'Department workplace assignment could not be confirmed',
                'No department workplace changes were submitted. Please try again.'
            );
            return;
        }
        if (!confirmed) return;
        form.dataset.hrisSubmitting = 'true';
        const submitButton = form.querySelector('[type="submit"]');
        if (submitButton instanceof HTMLButtonElement) {
            submitButton.disabled = true;
            submitButton.textContent = 'Assigning…';
        }
        form.submit();
    },
    async confirmBulkAssignment(event) {
        if (!this.selectedEmployeeIds.length) {
            window.hrisNotify('warning', 'No employees selected', 'Select at least one employee before assigning a workplace.');
            return;
        }
        const form = event.currentTarget;
        if (form.dataset.hrisSubmitting === 'true') return;
        let confirmed;
        try {
            confirmed = await window.HrisModal.confirm({
                type: 'form',
                title: 'Assign Workplace to Employees?',
                message: `The selected workplace will be assigned to ${this.selectedEmployeeIds.length} employee(s).`,
                confirmText: 'Assign Workplace',
            });
        } catch (error) {
            window.hrisNotify(
                'error',
                'Employee workplace assignment could not be confirmed',
                'No employee workplace changes were submitted. Please try again.'
            );
            return;
        }
        if (!confirmed) return;
        form.dataset.hrisSubmitting = 'true';
        const submitButton = form.querySelector('[type="submit"]');
        if (submitButton instanceof HTMLButtonElement) {
            submitButton.disabled = true;
            submitButton.textContent = 'Assigning…';
        }
        form.submit();
    },
});

window.leaveApplicationForm = (types, selectedId, workingDaysUrl) => ({
    types,
    selectedId: selectedId ? String(selectedId) : '',
    selectedType: null,
    startDate: '',
    endDate: '',
    workingDays: null,
    documentUploads: [],
    dayMessage: 'The server calculates weekdays and excludes configured holidays when dates are selected.',
    init() {
        this.selectedType = this.types.find((type) => String(type.id) === this.selectedId) ?? null;
        this.startDate = this.$root.querySelector('[name="start_date"]')?.value ?? '';
        this.endDate = this.$root.querySelector('[name="end_date"]')?.value ?? '';
        if (this.startDate && this.endDate) this.refreshDays();
    },
    updateType() {
        this.selectedType = this.types.find((type) => String(type.id) === this.selectedId) ?? null;
    },
    setDocuments(event) {
        this.documentUploads = Array.from(event.target.files ?? []).map((file, index) => ({
            name: file.name,
            index,
        }));
    },
    async refreshDays() {
        if (!this.startDate || !this.endDate) {
            this.workingDays = null;
            return;
        }
        this.dayMessage = 'Calculating working days…';
        try {
            const query = new URLSearchParams({ start: this.startDate, end: this.endDate });
            const response = await fetch(`${workingDaysUrl}?${query}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) throw new Error('Unable to calculate working days for these dates.');
            const result = await response.json();
            this.workingDays = result.working_days;
            this.dayMessage = 'Calculated by the HRIS using the current workweek and configured municipal holidays. HR may verify this value.';
        } catch (error) {
            this.workingDays = null;
            this.dayMessage = error.message;
        }
    },
});

document.addEventListener('alpine:init', () => {
    document.querySelectorAll('[data-lucide]').forEach((icon) => icon.setAttribute('aria-hidden', 'true'));
});

const animateDashboardStats = () => {
    if (prefersReducedMotion) return;

    document.querySelectorAll('.role-dashboard .stat-card > strong').forEach((element) => {
        const original = element.textContent?.trim() ?? '';
        const digits = original.replaceAll(',', '');
        const value = Number(digits);

        if (!/^\d+$/.test(digits) || !Number.isSafeInteger(value) || value === 0) return;

        const formatter = new Intl.NumberFormat('en-US');
        const duration = 700;
        let startTime;

        const update = (timestamp) => {
            startTime ??= timestamp;
            const progress = Math.min((timestamp - startTime) / duration, 1);
            const easedProgress = 1 - (1 - progress) ** 3;

            element.textContent = progress === 1
                ? original
                : formatter.format(Math.round(value * easedProgress));

            if (progress < 1) window.requestAnimationFrame(update);
        };

        window.requestAnimationFrame(update);
    });
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', animateDashboardStats, { once: true });
} else {
    animateDashboardStats();
}

window.drawAttendanceChart = (data) => {
    const canvas = document.getElementById('attendanceTrend');
    if (!canvas) return;
    const gridColor = document.documentElement.dataset.theme === 'dark' ? '#334155' : '#edf1f4';

    new Chart(canvas, {
        type: 'line',
        data: {
            labels: data.labels,
            datasets: [
                { label: 'Present', data: data.present, borderColor: '#1478b9', backgroundColor: '#1478b9', tension: .35 },
                { label: 'Late', data: data.late, borderColor: '#d5a500', backgroundColor: '#d5a500', tension: .35 },
                { label: 'Absent', data: data.absent, borderColor: '#c82027', backgroundColor: '#c82027', tension: .35 },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 7, font: { size: 10 } } } },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: gridColor } }, x: { grid: { display: false } } },
        },
    });
};

window.drawLeaveChart = (data) => {
    const canvas = document.getElementById('leaveApplicationsTrend');
    if (!canvas) return;
    const gridColor = document.documentElement.dataset.theme === 'dark' ? '#334155' : '#edf1f4';

    new Chart(canvas, {
        type: 'bar',
        data: {
            labels: data.labels,
            datasets: [{
                label: 'Applications filed',
                data: data.applications,
                backgroundColor: '#1478b9',
                borderRadius: 4,
                maxBarThickness: 26,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: gridColor } },
                x: { grid: { display: false } },
            },
        },
    });
};

Alpine.start();
