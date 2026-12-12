<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Validation\ValidationException;

/** Bound new writes before Laravel expands wildcard rules. Keep stored versions readable. */
trait BoundsSigningCollections
{
    private const MAX_PARTIES = 100;

    private const MAX_FIELDS = 1000;

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        $data = parent::validationData();
        $schema = is_array($data['field_schema'] ?? null) ? $data['field_schema'] : [];
        $this->limitEntries($data['recipients'] ?? null, 'recipients', self::MAX_PARTIES);
        $this->limitEntries($data['values'] ?? null, 'values', self::MAX_FIELDS);
        $this->limitEntries($schema['recipients'] ?? null, 'field_schema.recipients', self::MAX_PARTIES);
        $this->limitEntries($schema['fields'] ?? null, 'field_schema.fields', self::MAX_FIELDS);
        $order = $schema['signing_order'] ?? null;
        $this->limitEntries($order, 'field_schema.signing_order', self::MAX_PARTIES);
        if (is_array($order)) {
            $placements = 0;
            foreach ($order as $stage) {
                $placements += is_array($stage) ? count($stage) : 0;
                if ($placements > self::MAX_PARTIES) {
                    throw ValidationException::withMessages(['field_schema.signing_order' => 'Too many recipients across signing stages.']);
                }
            }
        }

        return $data;
    }

    private function limitEntries(mixed $entries, string $path, int $maximum): void
    {
        if (is_array($entries) && count($entries) > $maximum) {
            throw ValidationException::withMessages([$path => "At most {$maximum} entries are allowed."]);
        }
    }
}
