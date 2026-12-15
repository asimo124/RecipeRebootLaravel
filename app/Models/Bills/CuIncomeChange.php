<?php

namespace App\Models\Bills;

/**
 * A raise (positive) or cut (negative) to a paycheck, in effect from
 * paycheck_date forward for that half of the month (1st or 15th).
 */
class CuIncomeChange extends BillsModel
{
    protected $table = 'cu_income_change';

    protected $fillable = [
        'paycheck_date',
        'income_change',
    ];

    protected $casts = [
        'paycheck_date' => 'date:Y-m-d',
        'income_change' => 'float',
    ];
}
