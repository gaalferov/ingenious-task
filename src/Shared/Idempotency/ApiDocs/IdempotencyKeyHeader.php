<?php

declare(strict_types=1);

namespace Shared\Idempotency\ApiDocs;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Shared\Idempotency\EnsureIdempotency;

/**
 * API documentation (Scramble, a dev dependency): every route behind the `idempotent` middleware
 * gets the required `Idempotency-Key` header and the 400 the middleware answers without it.
 */
final class IdempotencyKeyHeader extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        if (! in_array(EnsureIdempotency::ALIAS, $routeInfo->route->gatherMiddleware(), true)) {
            return;
        }

        $header = Parameter::make(EnsureIdempotency::HEADER, 'header');
        $header->required(true);
        $header->description('A UUID chosen by the client. A retry with the same key replays the first answer.');
        $uuid = Schema::fromType(new StringType()->format('uuid'));
        assert($uuid instanceof Schema);
        $header->setSchema($uuid);
        $operation->addParameters([$header]);

        $body = new ObjectType;
        $body->addProperty('message', new StringType);
        $body->setRequired(['message']);
        $schema = Schema::fromType($body);
        assert($schema instanceof Schema);
        $operation->addResponse(
            Response::make(400)
                ->setDescription('The Idempotency-Key header is missing or not a UUID.')
                ->setContent('application/json', $schema),
        );
    }
}
