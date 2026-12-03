<?php

namespace App\Mail;

use App\Queue\WithQueueConfig;
use App\Support\SpaUrls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AdminSystemSummaryMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, WithQueueConfig;

    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct(
        public array $summary,
    ) {
        $this->initQueueConfig();
    }

    public function build(): self
    {
        $frequencyLabel = ucfirst((string) ($this->summary['frequency'] ?? 'daily'));

        return $this->subject("[System Update · {$frequencyLabel}] Storify Platform Overview")
            ->view('emails.admin.system-summary')
            ->with([
                'summary' => $this->summary,
                'frequencyLabel' => $frequencyLabel,
                'dashboardUrl' => SpaUrls::admin('/'),
            ]);
    }
}
