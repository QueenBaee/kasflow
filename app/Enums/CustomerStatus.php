<?php

namespace App\Enums;

enum CustomerStatus: string
{
    case Registered = 'registered';
    case Active = 'active';
    case Suspended = 'suspended';
    case Closed = 'closed';
}
