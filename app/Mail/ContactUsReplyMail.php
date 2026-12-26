<?php

namespace App\Mail;

use App\Models\ContactUs;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ContactUsReplyMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ContactUs $contactUs,
        public ?string $replySubject = null
    ) {
    }

    public function envelope(): Envelope
    {
        $appName = (string) config('app.name', 'ABC');
        $subject = trim((string) $this->replySubject) !== ''
            ? trim((string) $this->replySubject)
            : "Re: Your Contact Us Message - {$appName}";

        $fromAddress = config('mail.mailers.contact_us.from.address')
            ?: config('mail.from.address');
        $fromName = config('mail.mailers.contact_us.from.name')
            ?: config('mail.from.name', $appName);

        return new Envelope(
            from: $fromAddress ? new Address($fromAddress, $fromName) : null,
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->buildHtml(),
        );
    }

    protected function buildHtml(): string
    {
        $name = e($this->contactUs->name ?: 'Customer');
        $replyHtml = nl2br(e((string) $this->contactUs->reply));
        $originalMessageHtml = nl2br(e((string) $this->contactUs->message));
        $appName = e((string) config('app.name', 'ABC'));

        return <<<HTML
<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #222;">
  <p>Dear {$name},</p>
  <p>{$replyHtml}</p>
  <hr style="border: none; border-top: 1px solid #e5e5e5; margin: 20px 0;">
  <p style="color: #666; font-size: 13px; margin-bottom: 6px;"><strong>Your original message:</strong></p>
  <blockquote style="margin: 0; padding: 10px 14px; background: #f8f8f8; border-left: 3px solid #ccc; color: #555; font-size: 13px;">
    {$originalMessageHtml}
  </blockquote>
  <p style="margin-top: 20px;">Regards,<br>{$appName} Support Team</p>
</body>
</html>
HTML;
    }
}
