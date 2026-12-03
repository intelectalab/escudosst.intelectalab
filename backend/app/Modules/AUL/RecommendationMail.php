<?php

namespace App\Modules\AUL;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * M-AUL §10 «Curso recomendado» por correo (RN-AUL-29/30): el curso, el motivo visible, el enlace al curso y, salvo la
 * capacitación obligatoria del puesto, el enlace para darse de baja. Sin datos médicos.
 */
class RecommendationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $name,
        public readonly string $company,
        public readonly string $course,
        public readonly string $reason,
        public readonly string $url,
        public readonly ?string $unsubscribeUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Curso recomendado: '.$this->course.' · '.$this->company);
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->unsubscribeUrl ? ['List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>'] : []);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.course-recommendation', text: 'mail.course-recommendation-text');
    }
}
