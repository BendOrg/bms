<?php

namespace Modules\WorkHours\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Throwable;

/**
 * Sends one work-hours mail to one person from the queue, so the web request never waits on the
 * mail server (#204). It goes on the queue only once the caller's transaction commits, so a refused
 * change sends nothing. A send that fails is written to the audit trail with the given action, and
 * so is a job that dies before it can try (failed()). The scheduler drains the queue every minute.
 */
class SendWorkHoursMail implements ShouldQueue, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * @param  string  $action  the audit action for a failure, such as task_mail_failed
     * @param  string  $failure  the audit text for a failure; {email} stands for the address
     */
    public function __construct(
        public Contact $to,
        public Mailable $mail,
        public Model $about,
        public string $action,
        public string $failure,
    ) {}

    public function handle(): void
    {
        try {
            Mail::to($this->to)->send($this->mail);
        } catch (Throwable $e) {
            $this->audit($e);
        }
    }

    public function failed(Throwable $e): void
    {
        $this->audit($e);
    }

    private function audit(Throwable $e): void
    {
        AuditTrail::record('workhours', $this->action, $this->failure.' ('.$e::class.').', $this->about,
            personal: AuditTrail::contactEmailSlot($this->to));
    }
}
