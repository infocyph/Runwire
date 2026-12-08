<?php

declare(strict_types=1);

namespace Infocyph\Runwire\Supervisor\Enum;

/**
 * Selects the accounting scope and lifetime of a worker restart budget.
 */
enum RestartBudgetMode: string
{
    case GROUP_ROLLING = 'group_rolling';

    case SLOT_CONSECUTIVE = 'slot_consecutive';
}
