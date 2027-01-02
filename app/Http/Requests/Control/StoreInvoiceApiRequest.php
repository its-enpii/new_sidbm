<?php

declare(strict_types=1);

namespace App\Http\Requests\Control;

use App\Http\Requests\Admin\StoreInvoiceRequest;
use App\Services\Control\ControlApiPresenter;
use App\Services\Control\ControlTenantResolver;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

final class StoreInvoiceApiRequest extends StoreInvoiceRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function prepareForValidation(): void
    {
        $reference = $this->input('tenant_id');

        if ($reference === null || $reference === '') {
            $reference = $this->input('tenant_code', $this->input('tenant'));
        }

        if (is_string($reference) || is_int($reference)) {
            $tenant = app(ControlTenantResolver::class)->find($reference);
            if ($tenant !== null) {
                $this->merge(['tenant_id' => (int) $tenant->row_id]);
            }
        }

        parent::prepareForValidation();
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['application_id'] = ['nullable', 'integer', Rule::exists('applications', 'id')];

        return $rules;
    }

    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator): void {
                $items = $this->input('items');

                if (! is_array($items) || $items === []) {
                    return;
                }

                $valid = true;
                $hasPositiveSubtotal = false;

                foreach ($items as $item) {
                    if (! is_array($item)) {
                        $valid = false;

                        continue;
                    }

                    $quantity = $item['quantity'] ?? 1;
                    $unitPrice = $item['unit_price'] ?? ($item['price'] ?? 0);

                    if (! is_numeric($quantity) || ! is_numeric($unitPrice)) {
                        $valid = false;

                        continue;
                    }

                    try {
                        $subtotal = bcmul(
                            bcadd((string) $quantity, '0', 2),
                            bcadd((string) $unitPrice, '0', 2),
                            2,
                        );
                    } catch (Throwable) {
                        $valid = false;

                        continue;
                    }

                    if (bccomp($subtotal, '0', 2) === 1) {
                        $hasPositiveSubtotal = true;
                    }
                }

                if ($valid && ! $hasPositiveSubtotal) {
                    $validator->errors()->add('items', 'Total invoice harus lebih dari 0.');
                }
            },
        ];
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        throw new HttpResponseException(
            app(ControlApiPresenter::class)->error(
                'CONTROL_VALIDATION_FAILED',
                'Data yang dikirim tidak valid.',
                422,
                $validator->errors()->toArray(),
            ),
        );
    }
}
