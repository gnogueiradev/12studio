<?php

namespace Tests\Feature\Email;

use App\Email\EmailFamily;
use App\Email\Suppressions;
use App\Models\EmailSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SuppressionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_hard_bounce_blocks_every_family_but_internal(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_HARD_BOUNCE);

        foreach (EmailFamily::ALL as $family) {
            $this->assertSame(
                $family !== EmailFamily::INTERNAL,
                $suppressions->blocks('Ana@X.pt ', $family),
                $family,
            );
        }
    }

    public function test_a_complaint_blocks_marketing_but_not_transactional(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_COMPLAINT);

        $this->assertTrue($suppressions->blocks('ana@x.pt', EmailFamily::MARKETING));
        $this->assertFalse($suppressions->blocks('ana@x.pt', EmailFamily::TRANSACTIONAL));
    }

    /**
     * A regra da familia, num so sitio: a equipa nunca; o transacional so
     * pelo hard_bounce; as outras por qualquer motivo. O `blocks` e o
     * `blockedHashes` (o dos destinatarios das campanhas) dizem o mesmo.
     */
    public function test_each_family_is_blocked_by_its_reasons_in_blocks_and_blocked_hashes(): void
    {
        $suppressions = new Suppressions;
        $reasons = [
            EmailSuppression::REASON_HARD_BOUNCE,
            EmailSuppression::REASON_COMPLAINT,
            EmailSuppression::REASON_MANUAL,
            EmailSuppression::REASON_ERASURE,
        ];

        foreach ($reasons as $reason) {
            $suppressions->suppress("{$reason}@x.pt", $reason);
        }

        foreach (EmailFamily::ALL as $family) {
            $hashes = $suppressions->blockedHashes($family);

            foreach ($reasons as $reason) {
                $expected = match ($family) {
                    EmailFamily::INTERNAL => false,
                    EmailFamily::TRANSACTIONAL => $reason === EmailSuppression::REASON_HARD_BOUNCE,
                    // A erasure fica com a ReminderPermission (o consentimento provado depois dela).
                    EmailFamily::REMINDER => $reason !== EmailSuppression::REASON_ERASURE,
                    default => true,
                };
                $email = "{$reason}@x.pt";

                $this->assertSame($expected, $suppressions->blocks($email, $family), "{$family} / {$reason}");
                $this->assertSame($expected, isset($hashes[Suppressions::hash($email)]), "{$family} / {$reason} (hashes)");
            }
        }
    }

    public function test_an_erasure_keeps_only_the_hash(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_ERASURE);

        $row = EmailSuppression::query()->sole();
        $this->assertNull($row->email);
        $this->assertSame(Suppressions::hash('ana@x.pt'), $row->email_hash);
        $this->assertTrue($suppressions->blocks('ANA@x.pt', EmailFamily::CUSTOMER));
    }

    public function test_the_same_reason_twice_keeps_one_row(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_MANUAL);
        $suppressions->suppress(' Ana@x.pt', EmailSuppression::REASON_MANUAL);

        $this->assertSame(1, EmailSuppression::query()->count());
        $this->assertSame('ana@x.pt', EmailSuppression::query()->value('email'));
    }

    public function test_a_blank_address_is_never_stored_nor_blocked(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('  ', EmailSuppression::REASON_HARD_BOUNCE);
        $suppressions->suppress('', EmailSuppression::REASON_ERASURE);

        $this->assertSame(0, EmailSuppression::query()->count());
        $this->assertFalse($suppressions->blocks('', EmailFamily::MARKETING));
        $this->assertFalse($suppressions->blocks(' ', EmailFamily::TRANSACTIONAL));
        $this->assertNull($suppressions->reasonFor(' '));

        $suppressions->lift(' ', EmailSuppression::REASON_MANUAL);
        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_a_hard_bounce_after_a_complaint_still_blocks_transactional(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_COMPLAINT);
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_HARD_BOUNCE);

        $this->assertSame(2, EmailSuppression::query()->count());
        $this->assertTrue($suppressions->blocks('ana@x.pt', EmailFamily::TRANSACTIONAL));
    }

    public function test_an_erasure_clears_the_email_of_every_row_of_that_person(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_COMPLAINT);
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_HARD_BOUNCE);
        $suppressions->suppress('bia@x.pt', EmailSuppression::REASON_MANUAL);

        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_ERASURE);

        $this->assertSame(
            0,
            EmailSuppression::query()->where('email_hash', Suppressions::hash('ana@x.pt'))->whereNotNull('email')->count(),
        );
        $this->assertSame(
            'bia@x.pt',
            EmailSuppression::query()->where('reason', EmailSuppression::REASON_MANUAL)->value('email'),
        );
    }

    public function test_a_bounce_after_an_erasure_does_not_store_the_address_again(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_ERASURE);

        $suppressions->suppress('Ana@X.pt', EmailSuppression::REASON_HARD_BOUNCE);

        $row = EmailSuppression::query()->where('reason', EmailSuppression::REASON_HARD_BOUNCE)->sole();
        $this->assertNull($row->email);
        $this->assertTrue($suppressions->blocks('ana@x.pt', EmailFamily::TRANSACTIONAL));
    }

    public function test_every_suppression_sweeps_the_address_of_an_erased_person(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_HARD_BOUNCE);

        // Uma erasure que entrou sem passar por suppress() (a corrida).
        EmailSuppression::factory()->create([
            'email' => 'ana@x.pt',
            'email_hash' => Suppressions::hash('ana@x.pt'),
            'reason' => EmailSuppression::REASON_ERASURE,
        ]);

        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_COMPLAINT);

        $this->assertSame(3, EmailSuppression::query()->count());
        $this->assertSame(0, EmailSuppression::query()->whereNotNull('email')->count());
    }

    public function test_lift_removes_only_that_reason(): void
    {
        $suppressions = new Suppressions;
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_ERASURE);
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_COMPLAINT);

        $suppressions->lift('ana@x.pt', EmailSuppression::REASON_ERASURE);

        $this->assertSame(EmailSuppression::REASON_COMPLAINT, $suppressions->reasonFor('ana@x.pt'));
        $this->assertTrue($suppressions->blocks('ana@x.pt', EmailFamily::MARKETING));
    }

    public function test_reason_for_returns_the_strongest_reason(): void
    {
        $suppressions = new Suppressions;
        $this->assertNull($suppressions->reasonFor('ana@x.pt'));

        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_MANUAL);
        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_ERASURE);
        $this->assertSame(EmailSuppression::REASON_ERASURE, $suppressions->reasonFor('ana@x.pt'));

        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_COMPLAINT);
        $this->assertSame(EmailSuppression::REASON_COMPLAINT, $suppressions->reasonFor('ana@x.pt'));

        $suppressions->suppress('ana@x.pt', EmailSuppression::REASON_HARD_BOUNCE);
        $this->assertSame(EmailSuppression::REASON_HARD_BOUNCE, $suppressions->reasonFor('ana@x.pt'));
    }
}
