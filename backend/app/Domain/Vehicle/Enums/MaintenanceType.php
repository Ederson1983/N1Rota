<?php

namespace App\Domain\Vehicle\Enums;

/** Tipos de manutenção do Rota Livre. */
enum MaintenanceType: string
{
    case GeneralReview = 'general_review';
    case OilChange = 'oil_change';
    case Tires = 'tires';
    case Brakes = 'brakes';
    case Suspension = 'suspension';
    case Electrical = 'electrical';
    case Bodywork = 'bodywork';
    case Other = 'other';
}
