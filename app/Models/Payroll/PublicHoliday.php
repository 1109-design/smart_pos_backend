<?php

namespace App\Models\Payroll;

/** A business's extra public holiday, or a built-in one switched off. */
class PublicHoliday extends PayrollModel
{
    protected $table = 'public_holidays';
}
