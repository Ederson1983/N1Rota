<?php

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pagamento de uma despesa pessoal em uma competência (no máximo um por mês).
 *
 * @property string $id
 * @property string $expense_id
 * @property CarbonImmutable $competence
 * @property string $amount_paid
 * @property CarbonImmutable $paid_at
 */
class PersonalExpensePayment extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'finance.personal_expense_payments';

    protected $fillable = ['competence', 'amount_paid', 'paid_at'];

    protected function casts(): array
    {
        return [
            'competence' => 'immutable_date',
            'amount_paid' => 'decimal:2',
            'paid_at' => 'immutable_date',
        ];
    }
}
