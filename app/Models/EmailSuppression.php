<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EmailSuppressionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Um endereco a quem nao se escreve, por um motivo. Uma linha por motivo.
 * Num apagamento (erasure) o email fica a null e so resta o hash.
 *
 * @property int $id
 * @property string|null $email
 * @property string $email_hash
 * @property string $reason
 * @property string|null $source
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['email', 'email_hash', 'reason', 'source'])]
class EmailSuppression extends Model
{
    /** @use HasFactory<EmailSuppressionFactory> */
    use HasFactory;

    public const REASON_HARD_BOUNCE = 'hard_bounce';

    public const REASON_COMPLAINT = 'complaint';

    public const REASON_MANUAL = 'manual';

    public const REASON_ERASURE = 'erasure';
}
