<?php
namespace App\Http\Api\Modules\DnD\Compendium;

use App\Enum\DnD\Compendium\Conditions;
use App\Enum\DnD\Compendium\Elements;
use App\Enum\DnD\Compendium\ReactionTriggers;
use App\Enum\DnD\Compendium\Variables;
use App\Models\DnD\Compendium\Action;
use App\Models\DnD\Compendium\ActionCost;
use App\Models\DnD\Compendium\ReactionTrigger;
use App\Models\DnD\Compendium\Resource;
use App\Models\DnD\Compendium\Statblock;
use App\Models\DnD\Compendium\StatblockDc;
use App\Models\DnD\Compendium\Traits\ActionTrait;
use App\Models\DnD\Compendium\Traits\CompendiumTrait;
use App\Models\DnD\Compendium\Traits\ProficiencyTrait;
use App\Models\DnD\Compendium\Traits\ResistanceModifierTrait;
use App\Models\DnD\Compendium\Traits\ResourceTrait;
use App\Models\DnD\Compendium\Traits\RollModifierTrait;
use App\Models\DnD\Compendium\Traits\StatTrait;
use App\Models\DnD\Compendium\Traits\TraitVariable;
use App\Service\DnD\Compendium\ActionEffectService;
use App\Service\DnD\Compendium\CompendiumStateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The traits of the compendium, which give the creatures that have them proficiencies, modifiers, resources, actions and
 * resistances, along with variables of their own for their formulas to use
 */
class CompendiumTraitApi extends AbstractCompendiumApi
{
    public function __construct(CompendiumStateService $stateService, private readonly ActionEffectService $effectService)
    {
        parent::__construct($stateService);
    }

    /**
     * Creates a trait, which can be made unique to a creature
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
            // The creature a new trait is unique to, which can't be changed once it is made
            'statblock_uuid' => 'nullable|uuid|exists:' . Statblock::TABLE_NAME . ',uuid',
            'variables' => 'present|array|max:50',
            'variables.*.type' => ['required', 'string', Rule::in(TraitVariable::TYPES)],
            'variables.*.name' => 'required|string|max:64',
            // A variable can't take the name of one every trait has, as formulas would no longer know which is meant
            'variables.*.code' => ['required', 'string', 'max:' . StatblockDc::CODE_LENGTH, 'regex:' . StatblockDc::CODE_PATTERN, 'distinct',
                Rule::notIn(array_merge(...array_column(Variables::all(), 'names')))],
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
            'resources.*.increase' => 'boolean',
            'actions' => 'present|array|max:50',
            'actions.*.uuid' => 'nullable|uuid',
            'actions.*.name' => 'required|string|max:64',
            'actions.*.type' => 'required|integer|min:0|max:4',
            'actions.*.description' => 'nullable|string|max:5000',
            'actions.*.limit_type' => 'nullable|integer|min:0|max:3',
            'actions.*.limit_uses' => 'nullable|string|max:255',
            'actions.*.recharge_min' => 'nullable|integer|min:1|max:100',
            'actions.*.recharge_max' => 'nullable|integer|min:1|max:100',
            'actions.*.recharge_die' => ['nullable', 'integer', Rule::in(Action::RECHARGE_DICE)],
            'actions.*.legendary_cost' => 'nullable|integer|min:1|max:' . Action::MAX_LEGENDARY_COST,
            // What the action is called by when another action triggers it, which new actions have no uuid for yet
            'actions.*.key' => 'nullable|string|max:64',
            'actions.*.effects' => 'nullable|array',
            // The resources the action spends, by their code, without which it can't be used
            'actions.*.costs' => 'nullable|array|max:10',
            'actions.*.costs.*.resource' => 'required|string|max:64',
            'actions.*.costs.*.formula' => 'required|string|max:255',
            // What triggers the action, which reactions need and other actions don't have
            'actions.*.trigger' => 'nullable|array',
            'actions.*.trigger.event' => ['required_with:actions.*.trigger', 'string', Rule::in(array_keys(ReactionTriggers::EVENTS))],
            'actions.*.trigger.tag' => 'nullable|string|max:64',
            'actions.*.trigger.target' => ['nullable', 'string', Rule::in(ReactionTriggers::TARGETS)],
            'actions.*.trigger.range_ft' => 'nullable|integer|min:0|max:10000',
            'actions.*.trigger.timing' => ['nullable', 'string', Rule::in(ReactionTriggers::TIMINGS)],
            'actions.*.trigger.custom' => 'nullable|string|max:255',
        ] + $this->resistanceRules());
        if ($error !== null) {
            return $error;
        }

        // Effects branch as deep as they are made to, so they are checked by hand
        $keys = $this->actionKeys($request->input('actions'));
        $isAction = fn (string $key) => isset($keys[$key]) || Action::where('uuid', $key)->exists();
        foreach ($request->input('actions') as $entry) {
            $message = $this->validateTrigger($entry) ?? $this->validateLimit($entry);
            if ($message !== null) {
                return $this->respond(Response::HTTP_UNPROCESSABLE_ENTITY, "{$entry['name']}: $message");
            }
        }
        foreach ($request->input('actions') as $entry) {
            $message = $this->effectService->validate($entry['effects'] ?? [], $isAction, (int) $entry['type'] === Action::TYPE_REACTION);
            if ($message !== null) {
                return $this->respond(Response::HTTP_UNPROCESSABLE_ENTITY, "{$entry['name']}: $message");
            }
        }

        if ($trait_uuid !== null) {
            $trait = CompendiumTrait::find($trait_uuid);
            if ($trait === null) {
                return $this->notFound('Trait');
            }
        } else {
            $trait = new CompendiumTrait();
            $trait->statblock_uuid = $request->input('statblock_uuid');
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

        // Increases and costs can only be for resources that exist, or that the trait itself gives
        $given = [];
        foreach ($request->input('resources') as $resource) {
            if (empty($resource['increase'])) {
                $given[] = $this->makeCode($resource['name']);
            }
        }
        $exists = fn (string $code) => in_array($code, $given, true) || Resource::where('code', $code)->exists();
        foreach ($request->input('resources') as $resource) {
            if (!empty($resource['increase']) && !$exists($this->makeCode($resource['name']))) {
                return $this->respond(Response::HTTP_UNPROCESSABLE_ENTITY, "There is no resource called {$resource['name']} to increase");
            }
        }
        foreach ($request->input('actions') as $entry) {
            foreach ($entry['costs'] ?? [] as $cost) {
                if (!$exists($this->makeCode($cost['resource']))) {
                    return $this->respond(Response::HTTP_UNPROCESSABLE_ENTITY, "{$entry['name']}: there is no resource called {$cost['resource']} to spend");
                }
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
        TraitVariable::where('trait_uuid', $trait->uuid)->delete();
        foreach (array_values($request->input('variables')) as $position => $variable) {
            $trait->addVariable($variable['type'], trim($variable['name']), $variable['code'], $position);
        }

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
        // Resources the trait gives go first, so it can increase a resource it gives itself
        $entries = collect($request->input('resources'))->sortBy(fn (array $entry) => !empty($entry['increase']));
        foreach ($entries as $entry) {
            $code = $this->makeCode($entry['name']);
            if (!empty($entry['increase'])) {
                // An increase leaves the resource as the trait that gives it has it
                $resource = Resource::where('code', $code)->first();
                if ($resource !== null) {
                    $trait->addResource($resource, trim($entry['cap_formula']), true);
                }
                continue;
            }

            // Resources are shared by their code, so a trait that names an existing one gets that one
            $resource = Resource::firstOrNew(['code' => $code]);
            $resource->name = trim($entry['name']);
            $resource->recharge_interval = (int) $entry['recharge_interval'];
            $resource->save();

            $trait->addResource($resource, trim($entry['cap_formula']));
        }

        $this->replaceActions($trait, $request->input('actions'));
    }

    /**
     * Gets the keys the actions of a request can be triggered by, which are their uuid and the key they are given
     * @param array $entries The actions as given in the request
     * @return array<string, int> The index of the action by each of its keys
     */
    private function actionKeys(array $entries): array
    {
        $keys = [];
        foreach (array_values($entries) as $index => $entry) {
            foreach ([$entry['key'] ?? null, $entry['uuid'] ?? null] as $key) {
                if (is_string($key) && $key !== '') {
                    $keys[$key] = $index;
                }
            }
        }
        return $keys;
    }

    /**
     * Replaces the actions of the trait. Actions that were already there are updated in place so what hangs off them
     * stays, and actions that were removed are deleted unless another trait or an effect still uses them
     * @param array $entries The actions as given in the request, with the uuid of those that exist already
     */
    private function replaceActions(CompendiumTrait $trait, array $entries): void
    {
        $linked = ActionTrait::where('trait_uuid', $trait->uuid)->pluck('action_uuid')->all();

        $entries = array_values($entries);
        $saved = [];
        foreach ($entries as $index => $entry) {
            $action = !empty($entry['uuid']) && in_array($entry['uuid'], $linked, true) ? Action::find($entry['uuid']) : new Action();
            $action->name = trim($entry['name']);
            $action->type = (int) $entry['type'];
            $action->description = trim((string) ($entry['description'] ?? ''));
            $this->applyLimit($action, $entry);
            // Only legendary actions spend legendary actions, so the others keep the default
            $action->legendary_cost = $action->type === Action::TYPE_LEGENDARY ? (int) ($entry['legendary_cost'] ?? 1) : 1;
            $action->save();

            $saved[$index] = $action;
            if (!in_array($action->uuid, $linked, true)) {
                $trait->addAction($action);
            }
        }

        // The effects are saved once every action exists, as they can trigger actions that were only just created
        $uuids = array_map(fn (int $index) => $saved[$index]->uuid, $this->actionKeys($entries));
        foreach ($entries as $index => $entry) {
            $this->effectService->save($saved[$index], $entry['effects'] ?? [], $uuids);
            $this->replaceCosts($saved[$index], $entry['costs'] ?? []);
            $this->replaceTrigger($saved[$index], $saved[$index]->type === Action::TYPE_REACTION ? ($entry['trigger'] ?? null) : null);
        }
        $kept = array_map(fn (Action $action) => $action->uuid, $saved);

        foreach (array_diff($linked, $kept) as $uuid) {
            ActionTrait::where('trait_uuid', $trait->uuid)->where('action_uuid', $uuid)->delete();

            // What the action does belongs to it, and goes along with it
            $used = ActionTrait::where('action_uuid', $uuid)->exists();
            $action = $used ? null : Action::find($uuid);
            if ($action !== null) {
                $this->effectService->clear($action);
                $action->delete();
            }
        }
    }

    /**
     * Replaces the resources an action spends. The resources are checked to exist before anything is saved
     * @param array $costs The costs as given in the request, with the code of the resource and the formula of the amount
     */
    private function replaceCosts(Action $action, array $costs): void
    {
        ActionCost::where('action_uuid', $action->uuid)->delete();
        foreach ($costs as $entry) {
            $resource = Resource::where('code', $this->makeCode($entry['resource']))->first();
            if ($resource === null) {
                continue;
            }

            $cost = new ActionCost();
            $cost->action_uuid = $action->uuid;
            $cost->resource_uuid = $resource->uuid;
            $cost->cost_formula = trim($entry['formula']);
            $cost->save();
        }
    }

    /**
     * Checks how often an action can be used: limits per rest need a number of uses, and the range that recharges an
     * action needs to be on the die
     * @param array $entry The action as given in the request
     * @return string|null What is wrong, or null when nothing is
     */
    private function validateLimit(array $entry): ?string
    {
        $type = (int) ($entry['limit_type'] ?? Action::LIMIT_NONE);
        if ($type === Action::LIMIT_SHORT_REST || $type === Action::LIMIT_LONG_REST) {
            if (trim((string) ($entry['limit_uses'] ?? '')) === '') {
                return 'actions limited per rest need a number of uses';
            }
        } elseif ($type === Action::LIMIT_RECHARGE) {
            $die = (int) ($entry['recharge_die'] ?? 0);
            $min = (int) ($entry['recharge_min'] ?? 0);
            $max = (int) ($entry['recharge_max'] ?? 0);
            if ($die === 0 || $min === 0 || $max === 0) {
                return 'actions that recharge need a range and a die';
            }
            if ($min > $max || $max > $die) {
                return "the recharge range needs to go from low to high and fit on a d$die";
            }
        }
        return null;
    }

    /**
     * Sets how often an action can be used, leaving out what doesn't apply to the kind of limit
     * @param Action $action The action to set it on
     * @param array $entry The action as given in the request
     */
    private function applyLimit(Action $action, array $entry): void
    {
        $type = (int) ($entry['limit_type'] ?? Action::LIMIT_NONE);
        $perRest = $type === Action::LIMIT_SHORT_REST || $type === Action::LIMIT_LONG_REST;
        $recharge = $type === Action::LIMIT_RECHARGE;

        $action->limit_type = $type;
        $action->limit_uses = $perRest ? trim((string) $entry['limit_uses']) : null;
        $action->recharge_min = $recharge ? (int) $entry['recharge_min'] : null;
        $action->recharge_max = $recharge ? (int) $entry['recharge_max'] : null;
        $action->recharge_die = $recharge ? (int) $entry['recharge_die'] : null;
    }

    /**
     * Checks what triggers an action: reactions need a trigger, triggers by hand need their condition written out and
     * tags that are an element or condition need to be one
     * @param array $entry The action as given in the request
     * @return string|null What is wrong, or null when nothing is
     */
    private function validateTrigger(array $entry): ?string
    {
        $trigger = $entry['trigger'] ?? null;
        if ((int) $entry['type'] !== Action::TYPE_REACTION) {
            return null;
        }
        if ($trigger === null) {
            return 'a reaction needs a trigger';
        }

        $event = ReactionTriggers::EVENTS[$trigger['event']];
        if ($trigger['event'] === ReactionTriggers::CUSTOM && trim((string) ($trigger['custom'] ?? '')) === '') {
            return 'write out what triggers the reaction';
        }

        $tag = trim((string) ($trigger['tag'] ?? ''));
        if ($tag !== '' && $event['tag'] === ReactionTriggers::TAG_ELEMENT && !in_array($tag, Elements::all(), true)) {
            return "there is no element called $tag";
        }
        if ($tag !== '' && $event['tag'] === ReactionTriggers::TAG_CONDITION && !in_array($tag, Conditions::all(), true)) {
            return "there is no condition called $tag";
        }
        return null;
    }

    /**
     * Replaces what triggers an action. Only what applies to the event is kept, so a trigger by hand keeps only its
     * condition and an event without a roll has no timing
     * @param array|null $entry The trigger as given in the request, or null to remove it
     */
    private function replaceTrigger(Action $action, ?array $entry): void
    {
        if ($entry === null) {
            ReactionTrigger::where('action_uuid', $action->uuid)->delete();
            return;
        }

        $event = ReactionTriggers::EVENTS[$entry['event']];
        $custom = $entry['event'] === ReactionTriggers::CUSTOM;
        $tag = trim((string) ($entry['tag'] ?? ''));
        $target = $custom ? ReactionTriggers::SELF : ($entry['target'] ?? ReactionTriggers::SELF);

        $trigger = ReactionTrigger::where('action_uuid', $action->uuid)->first() ?? new ReactionTrigger();
        $trigger->action_uuid = $action->uuid;
        $trigger->event = $entry['event'];
        $trigger->tag = $event['tag'] === null || $tag === '' ? null : $tag;
        $trigger->target = $target;
        // Only what happens to someone else is limited by how far away it is
        $trigger->range_ft = $custom || $target === ReactionTriggers::SELF || !isset($entry['range_ft']) ? null : (int) $entry['range_ft'];
        $trigger->timing = $event['timed'] ? ($entry['timing'] ?? ReactionTriggers::AFTER_ROLL) : null;
        $trigger->custom = $custom ? trim($entry['custom']) : null;
        $trigger->save();
    }
}
