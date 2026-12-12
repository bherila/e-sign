<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Http\Requests\Agreements\StoreAgreementRequest;
use App\Http\Requests\Agreements\UpdateAgreementRequest;
use App\Http\Requests\Api\V1\StoreEnvelopeRequest;
use App\Http\Requests\Api\V1\UpdateEnvelopeRequest;
use App\Http\Requests\Templates\StoreTemplateVersionRequest;
use App\Http\Requests\Templates\UpdateTemplateVersionRequest;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class SigningCollectionLimitTest extends TestCase
{
    public function test_new_schema_writes_limit_fields_recipients_and_total_placements_before_validation(): void
    {
        foreach ([new StoreEnvelopeRequest, new StoreAgreementRequest, new StoreTemplateVersionRequest, new UpdateTemplateVersionRequest] as $request) {
            $sizes = ['fields' => 1000, 'recipients' => 100, 'signing_order' => 100];
            foreach ($sizes as $key => $size) {
                $items = array_fill(0, $size, []);
                $request->replace(['field_schema' => [$key => $items]]);
                $this->assertSame($items, $request->validationData()['field_schema'][$key]);
                $items[] = [];
                $request->replace(['field_schema' => [$key => $items]]);
                try {
                    $request->validationData();
                    $this->fail("Expected a limit for {$key}");
                } catch (ValidationException $e) {
                    $this->assertArrayHasKey('field_schema.'.$key, $e->errors());
                }
            }

            $request->replace(['field_schema' => ['signing_order' => [array_fill(0, 50, 'a'), array_fill(0, 51, 'b')]]]);
            try {
                $request->validationData();
                $this->fail('Count placements across stages.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('field_schema.signing_order', $e->errors());
            }
        }
    }

    public function test_contact_and_value_input_limits_apply_to_creation_and_update(): void
    {
        foreach ([new StoreEnvelopeRequest, new StoreAgreementRequest, new UpdateEnvelopeRequest, new UpdateAgreementRequest] as $request) {
            foreach (['recipients' => 100, 'values' => 1000] as $key => $size) {
                $request->replace([$key => array_fill(0, $size + 1, [])]);
                try {
                    $request->validationData();
                    $this->fail("Expected a limit for {$key}");
                } catch (ValidationException $e) {
                    $this->assertArrayHasKey($key, $e->errors());
                }
            }
        }
    }
}
