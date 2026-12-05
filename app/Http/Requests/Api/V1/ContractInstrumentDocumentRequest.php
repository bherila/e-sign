<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

/**
 * `GET /api/v1/contracts/{contract}/instruments/{instrument}/document` — the bytes of an imported
 * instrument, exactly as they were received.
 */
class ContractInstrumentDocumentRequest extends ApiRequest
{
    public function contractId(): string
    {
        return $this->routeValue('contract');
    }

    public function instrumentId(): string
    {
        return $this->routeValue('instrument');
    }
}
