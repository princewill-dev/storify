<?php

namespace App\Mail;

use App\Models\Business;
use App\Models\User;
use App\Queue\WithQueueConfig;
use App\Support\SpaUrls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AdminUserOnboardedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, WithQueueConfig;

    public function __construct(
        public User $user,
        public Business $business,
    ) {
        $this->initQueueConfig();
    }

    public function build(): self
    {
        return $this->subject('[New Onboarding] '.$this->business->name.' ('.$this->user->name.')')
            ->view('emails.admin.user-onboarded')
            ->with([
                'user' => $this->user,
                'business' => $this->business,
                'businessUrl' => SpaUrls::admin('/businesses/'.$this->business->business_code),
                'userUrl' => SpaUrls::admin('/users/'.$this->user->account_code),
            ]);
    }
}
