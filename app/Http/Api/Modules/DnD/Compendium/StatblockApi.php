<?php
namespace App\Http\Api\Modules\DnD\Compendium;

use App\Enum\DnD\Compendium\Variables;
use App\Models\DnD\Compendium\CreatureTemplate;
use App\Models\DnD\Compendium\Statblock;
use App\Models\DnD\Compendium\StatblockDc;
use App\Models\DnD\Compendium\Traits\CompendiumTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The creatures of the compendium, edited on its page, which responds with the updated compendium state
 */
class StatblockApi extends AbstractCompendiumApi
{
    /**
     * Gets the state of the compendium
     * @return JsonResponse The compendium state in JSON format
     */
    public function getCompendium(): JsonResponse
    {
        return $this->respond(Response::HTTP_OK, 'Compendium found', $this->stateService->getState());
    }

    /**
     * Creates a creature with only a name, leaving the rest at its defaults to be filled in on the page
     * @param Request $request The request parameters as given by Laravel
     * @return JsonResponse The uuid of the creature and the updated compendium state in JSON format
     */
    public function createStatblock(Request $request): JsonResponse
    {
        $error = $this->validateRequest($request, [
            'name' => 'required|string|max:64',
        ]);
        if ($error !== null) {
            return $error;
        }

        $statblock = new Statblock();
        $statblock->name = trim($request->get('name'));
        $statblock->base_size = 0;
        $statblock->base_ac = Statblock::DEFAULT_AC;
        $statblock->base_hp = 1;
        $statblock->temp_hp = 0;
        foreach (array_keys(Statblock::ABILITIES) as $column) {
            $statblock->$column = 10;
        }
        $statblock->base_walk_speed = 30;
        $statblock->save();

        return $this->respondWithState(Response::HTTP_CREATED, 'Creature created', ['uuid' => $statblock->uuid]);
    }

    /**
     * Updates a creature along with its creature templates, traits, the values it gives their set variables and its DCs.
     * Every field is required, as the page always sends the creature whole
     * @param Request $request The request parameters as given by Laravel
     * @param string $statblock_uuid The uuid of the creature
     * @return JsonResponse The updated compendium state in JSON format
     */
    public function editStatblock(Request $request, string $statblock_uuid): JsonResponse
    {
        $rules = [
            'name' => 'required|string|max:64',
            'base_size' => ['required', 'integer', Rule::in(array_keys(Statblock::SIZES))],
            'base_ac' => 'required|string|max:255',
            'base_hp' => 'required|integer|min:1|max:100000',
            'temp_hp' => 'nullable|integer|min:0|max:100000',
            'proficiency_bonus' => 'required|integer|min:0|max:20',
            'legendary_actions' => 'nullable|integer|min:0|max:' . Statblock::MAX_LEGENDARY_ACTIONS,
            'templates' => 'present|array',
            'templates.*' => 'string|distinct|exists:' . CreatureTemplate::TABLE_NAME . ',code',
            'traits' => 'present|array',
            'traits.*' => 'uuid|distinct|exists:' . CompendiumTrait::TABLE_NAME . ',uuid',
            'dcs' => 'present|array|max:50',
            'dcs.*.name' => 'required|string|max:64',
            // A DC can't take the name of a variable that already exists, as formulas would no longer know which is meant
            'dcs.*.code' => ['required', 'string', 'max:' . StatblockDc::CODE_LENGTH, 'regex:' . StatblockDc::CODE_PATTERN, 'distinct',
                Rule::notIn(array_merge(...array_column(Variables::all(), 'names')))],
            'dcs.*.formula' => 'required|string|max:255',
            // The values the creature gives the set variables of its traits, by the uuid of the trait and then the code
            'trait_values' => 'nullable|array',
            'trait_values.*' => 'array',
            'trait_values.*.*' => 'nullable|string|max:255',
        ];
        foreach (array_keys(Statblock::ABILITIES) as $column) {
            $rules[$column] = 'required|integer|min:0|max:100';
        }
        foreach (Statblock::SAVES as $column) {
            $rules[$column] = ['required', 'numeric', Rule::in(Statblock::SAVE_LEVELS)];
        }
        foreach (array_keys(Statblock::SPEEDS) as $column) {
            $rules[$column] = $column === 'base_walk_speed' ? 'required|integer|min:0|max:1000' : 'nullable|integer|min:0|max:1000';
        }

        $error = $this->validateRequest($request, $rules);
        if ($error !== null) {
            return $error;
        }

        $statblock = Statblock::find($statblock_uuid);
        if ($statblock === null) {
            return $this->notFound('Creature');
        }

        $majors = CreatureTemplate::whereIn('code', $request->input('templates', []))->where('type_rank', CreatureTemplate::MAJOR)->count();
        if ($majors > 1) {
            return $this->respond(Response::HTTP_BAD_REQUEST, 'A creature can only have one major type');
        }

        $foreign = CompendiumTrait::whereIn('uuid', $request->input('traits', []))
            ->whereNotNull('statblock_uuid')
            ->where('statblock_uuid', '!=', $statblock->uuid)
            ->exists();
        if ($foreign) {
            return $this->respond(Response::HTTP_BAD_REQUEST, 'A unique trait can only be given to its own creature');
        }

        DB::transaction(function () use ($request, $statblock) {
            $statblock->name = trim($request->get('name'));
            $statblock->base_size = $request->integer('base_size');
            $statblock->base_ac = trim($request->get('base_ac'));
            $statblock->base_hp = $request->integer('base_hp');
            $statblock->temp_hp = $request->integer('temp_hp');
            $statblock->proficiency_bonus = $request->integer('proficiency_bonus');
            $statblock->legendary_actions = $request->integer('legendary_actions');
            foreach (array_keys(Statblock::ABILITIES) as $column) {
                $statblock->$column = $request->integer($column);
            }
            foreach (Statblock::SAVES as $column) {
                $statblock->$column = $request->float($column);
            }
            foreach (array_keys(Statblock::SPEEDS) as $column) {
                $statblock->$column = $request->filled($column) ? $request->integer($column) : null;
            }
            $statblock->save();

            $statblock->syncCreatureTemplates($request->input('templates', []));
            $statblock->syncTraits($request->input('traits', []));
            $statblock->syncTraitValues($request->input('trait_values') ?? []);
            $statblock->syncDcs($request->input('dcs', []));
        });

        return $this->respondWithState(Response::HTTP_OK, 'Creature saved');
    }

    /**
     * Deletes a creature. Its links to creature templates and traits, and the traits unique to it, are removed with it
     * @param string $statblock_uuid The uuid of the creature
     * @return JsonResponse The updated compendium state in JSON format
     */
    public function deleteStatblock(string $statblock_uuid): JsonResponse
    {
        $statblock = Statblock::find($statblock_uuid);
        if ($statblock === null) {
            return $this->notFound('Creature');
        }

        $statblock->delete();

        return $this->respondWithState(Response::HTTP_OK, 'Creature deleted');
    }
}
