<?php

// Shared by the worker and the gateway. Everything secret comes from the
// environment; nothing here belongs in version control.

use JBadarneh\JoFotara\Compliance\ComplianceEngine;
use JBadarneh\JoFotara\Compliance\Invoice\Supplier;
use JBadarneh\JoFotara\Compliance\Submission\HttpJoFotaraClient;

// In a clone of this repository, or installed in another project's vendor directory
$autoload = __DIR__.'/../../vendor/autoload.php';
require is_file($autoload) ? $autoload : __DIR__.'/../../../../autoload.php';

$env = fn (string $name): string => getenv($name) ?: throw new RuntimeException("Set the environment variable $name");

return ComplianceEngine::create(
    new PDO($env('JOFOTARA_DB_DSN'), getenv('JOFOTARA_DB_USER') ?: null, getenv('JOFOTARA_DB_PASSWORD') ?: null),
    new Supplier(
        name: $env('JOFOTARA_SUPPLIER_NAME'),
        taxNumber: $env('JOFOTARA_SUPPLIER_TAX_NUMBER'),
        incomeSourceSequence: $env('JOFOTARA_INCOME_SOURCE'),
        taxRegistered: $env('JOFOTARA_TAX_REGISTERED') === 'yes',
        invoiceCurrencies: ['JOD', 'USD', 'QAR', 'SAR', 'EUR'],
    ),
    new HttpJoFotaraClient($env('JOFOTARA_CLIENT_ID'), $env('JOFOTARA_SECRET_KEY')),
    integrityKey: $env('JOFOTARA_INTEGRITY_KEY'),
);
