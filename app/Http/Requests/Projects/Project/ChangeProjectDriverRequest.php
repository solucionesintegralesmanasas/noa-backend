<?php

declare(strict_types=1);

namespace App\Http\Requests\Projects\Project;

use App\Http\Requests\Procedure\Radicacion\ValidaEmpresaDelContexto;
use App\Http\Requests\ServiceDeliveryControlSheet\ValidaPertenenciaPcp;
use App\Traits\HandlesApiResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Cambio de conductor asignado a un vehículo dentro de un proyecto.
 *
 * Retira al conductor saliente (conservando su historial y planillas previas),
 * activa al conductor entrante sobre el mismo vehículo y transfiere únicamente
 * las planillas abiertas a partir de la fecha actual.
 */
class ChangeProjectDriverRequest extends FormRequest
{
    use HandlesApiResponse, ValidaEmpresaDelContexto, ValidaPertenenciaPcp;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->prepararEmpresaDelContexto();
    }

    public function rules(): array
    {
        return [
            'company_uuid' => ['required', 'uuid', 'exists:companies,uuid', $this->reglaEmpresaDelContexto()],
            'vehicle_uuid' => ['required', 'uuid', $this->reglaVehiculoDelContexto()],
            'outgoing_third_party_uuid' => ['required', 'uuid', $this->reglaTerceroDelContexto()],
            'incoming_third_party_uuid' => [
                'required',
                'uuid',
                'different:outgoing_third_party_uuid',
                $this->reglaTerceroDelContexto(),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'company_uuid.required' => 'El campo empresa es obligatorio.',
            'company_uuid.uuid' => 'El campo empresa debe ser un UUID válido.',
            'company_uuid.exists' => 'La empresa seleccionada no existe.',
            'vehicle_uuid.required' => 'El vehículo es obligatorio para el cambio de conductor.',
            'vehicle_uuid.uuid' => 'El vehículo debe ser un UUID válido.',
            'outgoing_third_party_uuid.required' => 'El conductor actual es obligatorio.',
            'outgoing_third_party_uuid.uuid' => 'El conductor actual debe ser un UUID válido.',
            'incoming_third_party_uuid.required' => 'Selecciona el nuevo conductor.',
            'incoming_third_party_uuid.uuid' => 'El nuevo conductor debe ser un UUID válido.',
            'incoming_third_party_uuid.different' => 'El nuevo conductor debe ser diferente al conductor actual.',
        ];
    }

    public function attributes(): array
    {
        return [
            'company_uuid' => 'empresa',
            'vehicle_uuid' => 'vehículo',
            'outgoing_third_party_uuid' => 'conductor actual',
            'incoming_third_party_uuid' => 'nuevo conductor',
        ];
    }

    public function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(
            $this->validationErrorResponse($validator->errors()->toArray())
        );
    }
}
