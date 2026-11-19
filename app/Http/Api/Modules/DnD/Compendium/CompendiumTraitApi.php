<?php
namespace App\Http\Api\Modules\DnD\Compendium;

use App\Models\DnD\Compendium\Action;
use App\Models\DnD\Compendium\ActionCost;
use App\Models\DnD\Compendium\ActionEffect;
use App\Models\DnD\Compendium\Resource;
use App\Models\DnD\Compendium\Traits\ActionTrait;
use App\Models\DnD\Compendium\Traits\CompendiumTrait;
use App\Models\DnD\Compendium\Traits\ProficiencyTrait;
use App\Models\DnD\Compendium\Traits\ResistanceModifierTrait;
use App\Models\DnD\Compendium\Traits\ResourceTrait;
use App\Models\DnD\Compendium\Traits\RollModifierTrait;
use App\Models\DnD\Compendium\Traits\StatTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The traits of the compendium, which give the creatures that have them proficiencies, modifiers, resources, actions and
 * resistances
 */
class CompendiumTraitApi extends AbstractCompendiumApi
{
    /**
     * Creates a trait
     * @param Request $request The request parameters as given by Laravel
     * @return JsonResponse The uuid of the trait and the updated compendium state in JSON format
     */
    public function createTrait(Request $request): JsonResponse
    {
        return $this->saveTrait($request, null);
    }

    /**
     * Updates a trait. Every field is required, as the page always sends the trait whole
     * @param Request $request The request parameters as given by Laravel
     * @param string $trait_uuid The uuid of the trait
     * @return JsonResponse The uuid of the trait and the updated compendium state in JSON format
     */
    public function editTrait(Request $request, string $trait_uuid): JsonResponse
    {
        return $this->saveTrait($request, $trait_uuid);
    }

    /**
     * Makes a code such as "SLEIGHT_OF_HAND" from a name such as "Sleight of hand"
     */
    private function makeCode(string $name): string
    {
        return Str::upper(Str::slug(trim($name), '_'));
    }

    /**
     * Creates or updates a trait from the request. Everything it grants is replaced by what is given
     * @param string|null $trait_uuid The uuid of the trait to update, or null to create one
     */
    private function saveTrait(Request $request, ?string $trait_uuid): JsonResponse
    {
        $error = $this->validateRequest($request, [
            'name' => 'required|string|max:64',
            'description' => 'nullable|string|max:5000',
            'stats' => 'present|array|max:50',
            'stats.*.stat' => 'required|string|max:64',
            'stats.*.formula' => 'required|string|max:255',
            'rolls' => 'present|array|max:50',
            'rolls.*.roll_type' => 'required|string|max:64',
            'rolls.*.formula' => 'required|string|max:255',
            'proficiencies' => 'present|array|max:50',
            'proficiencies.*.skill' => 'required|string|max:64',
            'proficiencies.*.level' => ['required', 'numeric', Rule::in([0.5, 1, 2])],
            'resources' => 'present|array|max:50',
            'resources.*.name' => 'required|string|max:64',
            'resources.*.cap_formula' => 'required|string|max:255',
            'resources.*.recharge_interval' => 'required|integer|min:0|max:3',
            'actions' => 'present|array|max:50',
            'actions.*.uuid' => 'nullable|uuid',
            'actions.*.name' => 'required|string|max:64',
            'actions.*.type' => 'required|integer|min:0|max:4',
            'actions.*.description' => 'nullable|string|max:5000',
        ] + $this->resistanceRules());
        if ($error !== null) {
            return $error;
        }

        if ($trait_uuid !== null) {
            $trait = CompendiumTrait::find($trait_uuid);
            if ($trait === null) {
                return $this->notFound('Trait');
            }
        } else {
            $trait = new CompendiumTrait();
        }

        foreach (['stats' => 'stat', 'rolls' => 'roll_type', 'proficiencies' => 'skill'] as $list => $field) {
            foreach ($request->input($list) as $entry) {
                if ($this->makeCode($entry[$field]) === '') {
                    return $this->respond(Response::HTTP_BAD_REQUEST, 'Names need letters or numbers to make a code from');
                }
            }
        }
        foreach ($request->input('resources') as $resource) {
            if ($this->makeCode($resource['name']) === '') {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'Names need letters or numbers to make a code from');
            }
        }

        DB::transaction(function () use ($request, $trait) {
            $trait->name = trim($request->get('name'));
            $trait->description = trim((string) $request->get('description'));
            $trait->save();

            $this->replaceLinks($trait, $request);
        });

        return $this->respondWithState($trait_uuid === null ? Response::HTTP_CREATED : Response::HTTP_OK,
            $trait_uuid === null ? 'Trait created' : 'Trait saved', ['uuid' => $trait->uuid]);
    }

    /**
     * Replaces what the trait grants by what the request gives
     */
    private function replaceLinks(CompendiumTrait $trait, Request $request): void
    {
        StatTrait::where('trait_uuid', $trait->uuid)->delete();
        foreach ($request->input('stats') as $stat) {
            $trait->addStatModifier($this->makeCode($stat['stat']), trim($stat['formula']));
        }

        RollModifierTrait::where('trait_uuid', $trait->uuid)->delete();
        foreach ($request->input('rolls') as $roll) {
            $trait->addRollModifier($this->makeCode($roll['roll_type']), trim($roll['formula']));
        }

        ProficiencyTrait::where('trait_uuid', $trait->uuid)->delete();
        foreach ($request->input('proficiencies') as $proficiency) {
            $trait->addProficiency($this->makeCode($proficiency['skill']), (float) $proficiency['level']);
        }

        ResistanceModifierTrait::where('trait_uuid', $trait->uuid)->delete();
        foreach ($this->findResistanceModifiers($request->input('resistances')) as $modifier) {
            $trait->addResistanceModifier($modifier);
        }

        ResourceTrait::where('trait_uuid', $trait->uuid)->delete();
        foreach ($request->input('resources') as $entry) {
            // Resources are shared by their code, so a trait that names an existing one gets that one
            $resource = Resource::firstOrNew(['code' => $this->makeCode($entry['name'])]);
            $resource->name = trim($entry['name']);
            $resource->recharge_interval = (int) $entry['recharge_interval'];
            $resource->save();

            $trait->addResource($resource, trim($entry['cap_formula']));
        }

        $this->replaceActions($trait, $request->input('actions'));
    }

    /**
     * Replaces the actions of the trait. Actions that were already there are updated in place so what hangs off them
     * stays, and actions that were removed are deleted unless another trait or an effect still uses them
     * @param array $entries The actions as given in the request, with the uuid of those that exist already
     */
    private function replaceActions(CompendiumTrait $trait, array $entries): void
    {
        $linked = ActionTrait::where('trait_uuid', $trait->uuid)->pluck('action_uuid')->all();

        $kept = [];
        foreach ($entries as $entry) {
            $action = !empty($entry['uuid']) && in_array($entry['uuid'], $linked, true) ? Action::find($entry['uuid']) : new Action();
            $action->name = trim($entry['name']);
            $action->type = (int) $entry['type'];
            $action->description = trim((string) ($entry['description'] ?? ''));
            $action->save();

            $kept[] = $action->uuid;
            if (!in_array($action->uuid, $linked, true)) {
                $trait->addAction($action);
            }
        }

        foreach (array_diff($linked, $kept) as $uuid) {
            ActionTrait::where('trait_uuid', $trait->uuid)->where('action_uuid', $uuid)->delete();

            $used = ActionTrait::where('action_uuid', $uuid)->exists()
                || ActionEffect::where('action_uuid', $uuid)->exists()
                || ActionCost::where('action_uuid', $uuid)->exists();
            if (!$used) {
                Action::where('uuid', $uuid)->delete();
            }
        }
    }
}
