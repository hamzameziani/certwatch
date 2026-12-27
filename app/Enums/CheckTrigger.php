<?php

namespace App\Enums;

enum CheckTrigger: string
{
    case Scheduled = 'scheduled';
    case Manual = 'manual';
}
