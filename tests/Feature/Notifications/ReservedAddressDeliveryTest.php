<?php

use App\Domain\Notifications\Mail\NotificationMail;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Services\Notifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/*
| Acceptance closure (MariaDB ops rehearsal): production never mails a reserved address (.local, .test, example.* — the
| demo accounts; SuppressUndeliverableMail), yet such a delivery was recorded as "sent". It is now recorded as not sent,
| with the reason, and not retried. Real addresses are untouched, and nothing changes outside production.
*/

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->demo = tenantUser($this->tenant, [], ['email' => 'asha.rao@demo.local']);
    $this->real = tenantUser($this->tenant, [], ['email' => 'asha.rao@humiq.one']);
});

function deliverEmailTo(array $users): Collection
{
    return app(Notifier::class)->send($users, ['email'], 'Payslip ready', 'Your payslip is ready.')
        ->map(fn (NotificationDelivery $delivery) => $delivery->refresh());
}

it('records e-mail to a reserved address on production as not sent, and still mails real addresses', function () {
    Mail::fake();
    app()->instance('env', 'production');
    try {
        $deliveries = deliverEmailTo([$this->demo, $this->real])->keyBy('user_id');
    } finally {
        app()->instance('env', 'testing');
    }

    expect($deliveries[$this->demo->id]->status)->toBe('not_sent')
        ->and($deliveries[$this->demo->id]->error)->toContain('reserved domain')
        ->and($deliveries[$this->real->id]->status)->toBe('sent');
    Mail::assertSentCount(1);
    Mail::assertSent(NotificationMail::class, fn (NotificationMail $mail) => $mail->hasTo('asha.rao@humiq.one'));
});

it('leaves reserved addresses alone outside production', function () {
    Mail::fake();

    expect(deliverEmailTo([$this->demo])->first()->status)->toBe('sent');
});
