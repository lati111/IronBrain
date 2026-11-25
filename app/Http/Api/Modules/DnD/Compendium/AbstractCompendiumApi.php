<?php
namespace App\Http\Api\Modules\DnD\Compendium;

use App\Enum\DnD\Compendium\Elements;
use App\Http\Api\AbstractApi;
use App\Http\Api\Modules\DnD\Restaurant\Traits\RespondsWithErrors;
use App\Models\DnD\Compendium\ResistanceModifier;
use App\Service\DnD\Compendium\CompendiumStateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

/**
 * The parts of the compendium managed on its page, which respond with the updated compendium state
 */
abstract class AbstractCompendiumApi extends AbstractApi
{
    use RespondsWithErrors;

    public function __construct(protected readonly CompendiumStateService $stateService)
    {
    }

    /**
     * The validation rules for a list of resistance modifiers
     * @return array The rules, by field
     */
    protected function resistanceRules(): array
    {
        return [
            'resistances' => 'present|array|max:50',
            'resistances.*.element' => ['required', 'string', Rule::in(Elements::all())],
            'resistances.*.stage' => 'required|integer|min:-100|max:100',
            'resistances.*.cap' => 'required|integer|min:-' . ResistanceModifier::MAX_GRADE . '|max:' . ResistanceModifier::MAX_GRADE,
            'resistances.*.is_reduction' => 'required|boolean',
        ];
    }

    /**
     * Gets the resistance modifiers of a validated request, each only once. Modifiers are shared, so identical ones are
     * reused instead of created again
     * @param array $resistances The resistances as given in the request
     * @return ResistanceModifier[] The modifiers
     */
    protected function findResistanceModifiers(array $resistances): array
    {
        $modifiers = [];
        foreach ($resistances as $resistance) {
            $modifier = ResistanceModifier::firstOrCreate([
                'element' => $resistance['element'],
                'stage' => (int) $resistance['stage'],
                'cap' => (int) $resistance['cap'],
                'is_reduction' => filter_var($resistance['is_reduction'], FILTER_VALIDATE_BOOLEAN),
            ]);
            $modifiers[$modifier->uuid] = $modifier;
        }

        return array_values($modifiers);
    }

    /**
     * Responds with the updated state of the compendium
     * @param int $status The status code
     * @param string $message The message
     * @param array $data Anything to respond with ahead of the compendium state, such as the uuid of what was created
     * @return JsonResponse The data and the compendium state in JSON format
     */
    protected function respondWithState(int $status, string $message, array $data = []): JsonResponse
    {
        return $this->respond($status, $message, $data + ['compendium' => $this->stateService->getState()]);
    }
}
