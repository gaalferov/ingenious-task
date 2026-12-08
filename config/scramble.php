<?php

use Modules\Invoices\Presentation\ApiDocs\InvoiceErrorResponses;
use Modules\Invoices\Presentation\ApiDocs\InvoicesOperations;
use Shared\Idempotency\ApiDocs\IdempotencyKeyHeader;

// Scramble builds the OpenAPI description from the routes, form requests and resources; it is a
// dev dependency. `make openapi` writes docs/openapi.json; the UI is served at /docs/api locally.
// What the code cannot tell lives in ApiDocs classes, not in controllers. Keys not listed here
// keep the package defaults.
return [
    'api_path' => 'api',

    'info' => [
        'version' => env('API_VERSION', '1.0.0'),
        'description' => 'Create, view and send invoices. Every POST needs a UUID `Idempotency-Key`: a retry with the same key replays the first answer. Sending answers 202 at once; the email goes out asynchronously, and the delivery hook moves the invoice to `sent-to-client`.',
    ],

    'ui' => [
        'title' => 'Invoices API',
    ],

    'extensions' => [
        IdempotencyKeyHeader::class,
        InvoicesOperations::class,
        InvoiceErrorResponses::class,
    ],
];
