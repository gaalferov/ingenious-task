<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\ApiDocs;

use Dedoc\Scramble\Extensions\ExceptionToResponseExtension;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObject;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;

/**
 * API documentation (Scramble, a dev dependency): the HTTP answer of each domain exception that an
 * action declares with `@throws`. It mirrors the mapping in `InvoicesServiceProvider`;
 * `ApiDocumentationTest` renders every exception listed here and fails if the two disagree.
 */
final class InvoiceErrorResponses extends ExceptionToResponseExtension
{
    /** @var array<class-string, array{int, string}> */
    public const array RESPONSES = [
        InvoiceNotFound::class => [404, 'No invoice with this id.'],
        InvalidStatusTransition::class => [409, 'The status does not allow it, e.g. the invoice is not a draft.'],
        InvoiceCannotBeSent::class => [422, 'The invoice has no product lines.'],
        InvalidInvoiceData::class => [422, 'A value breaks a domain rule, e.g. the total is too large.'],
    ];

    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && array_key_exists($type->name, self::RESPONSES);
    }

    public function toResponse(Type $type): ?Response
    {
        if (! $type instanceof ObjectType) {
            return null;
        }

        [$status, $description] = self::RESPONSES[$type->name];

        $body = new OpenApiObject;
        $body->addProperty('message', new StringType);
        $body->setRequired(['message']);
        $schema = Schema::fromType($body);
        assert($schema instanceof Schema);

        return Response::make($status)
            ->setDescription($description)
            ->setContent('application/json', $schema);
    }
}
