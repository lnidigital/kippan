<?php

namespace App\Enums;

enum AccountKind: string
{
    case Cash = 'cash';
    case Checking = 'checking';
    case Savings = 'savings';
    case Card = 'card';
}
