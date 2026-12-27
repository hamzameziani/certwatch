<?php

namespace App\Enums;

enum ThresholdRecordState: string
{
    case Sent = 'sent';
    case Superseded = 'superseded';
}
