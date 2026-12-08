<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\ApiDocs;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;

/**
 * API documentation (Scramble, a dev dependency): the Invoices routes form one group, and their
 * `invoiceId` is a UUID.
 */
final class InvoicesOperations extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        if (! str_starts_with((string) $routeInfo->route->getName(), 'invoices.')) {
            return;
        }

        $operation->setTags(['Invoices']);

        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->in === 'path' && $parameter->name === 'invoiceId') {
                $parameter->description('The invoice id, a UUID.');
                $uuid = Schema::fromType(new StringType()->format('uuid'));
                assert($uuid instanceof Schema);
                $parameter->setSchema($uuid);
            }
        }
    }
}
