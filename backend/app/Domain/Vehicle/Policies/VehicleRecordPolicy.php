<?php

namespace App\Domain\Vehicle\Policies;

use App\Domain\Finance\Policies\ProfileRecordPolicy;

/** Pagamentos de aluguel e manutenções: mesmas regras de tenant e perfil dos lançamentos. */
final class VehicleRecordPolicy extends ProfileRecordPolicy {}
