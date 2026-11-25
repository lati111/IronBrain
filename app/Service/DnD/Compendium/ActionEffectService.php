<?php

namespace App\Service\DnD\Compendium;

use App\Enum\DnD\Compendium\Conditions;
use App\Enum\DnD\Compendium\Elements;
use App\Models\DnD\Compendium\Action;
use App\Models\DnD\Compendium\ActionEffect;
use App\Models\DnD\Compendium\Attack;
use App\Models\DnD\Compendium\AttackEffect;
use App\Models\DnD\Compendium\AttackResultEffect;
use App\Models\DnD\Compendium\Check;
use App\Models\DnD\Compendium\CheckEffect;
use App\Models\DnD\Compendium\CheckResultEffect;
use App\Models\DnD\Compendium\ConditionEffect;
use App\Models\DnD\Compendium\DamageEffect;
use App\Models\DnD\Compendium\Effect;
use App\Models\DnD\Compendium\HalfDamageEffect;
use App\Models\DnD\Compendium\HealEffect;
use App\Models\DnD\Compendium\OpposedCheck;
use App\Models\DnD\Compendium\OpposedCheckEffect;
use App\Models\DnD\Compendium\OpposedCheckResultEffect;
use App\Models\DnD\Compendium\ReactionModifierEffect;
use App\Models\DnD\Compendium\SavingThrow;
use App\Models\DnD\Compendium\SavingThrowEffect;
use App\Models\DnD\Compendium\SavingThrowResultEffect;
use App\Models\DnD\Compendium\TriggerActionEffect;

/**
 * Stores and describes what an action does, as a tree of effects. An effect deals damage, heals, gives a condition,
 * triggers another action, or makes a roll (an attack roll, saving throw, check or opposed check). A roll has effects of
 * its own for each of its results, which can be rolls in turn, so a hit can force a saving throw that poisons the target
 * on a failure. Reactions can also change the roll that triggered them, such as giving it disadvantage or taking some of
 * its damage off, and a successful saving throw can halve the damage of a failed one
 */
class ActionEffectService
{
    public const string DAMAGE = 'damage';
    public const string HEAL = 'heal';
    public const string CONDITION = 'condition';
    public const string TRIGGER = 'trigger';
    /** Changes the roll that triggered the reaction, which only reactions can do */
    public const string MODIFY_ROLL = 'modify_roll';
    /** Halves the damage of a failed saving throw, which only a successful one can do */
    public const string HALF_DAMAGE = 'half_damage';

    /** The kind of roll a saving throw is */
    private const string SAVING_THROW = 'saving_throw';

    /** The result type of the effects of a roll that happen whatever its result */
    public const int ALWAYS = -1;

    /** How deep effects can branch, counting the effects of the action itself as the first level */
    public const int MAX_DEPTH = 6;
    /** How many effects an action can have in all */
    public const int MAX_EFFECTS = 100;

    /**
     * The rolls an effect can make, by kind. Each lists the model of the roll, the model making the roll from an effect,
     * the model linking a result of the roll to its effects, the column pointing at the roll in both of those, the
     * fields of the roll, the ones of them that are required, and the results it can have by their result type
     */
    private const array ROLLS = [
        'attack' => [
            'model' => Attack::class,
            'effect_model' => AttackEffect::class,
            'result_model' => AttackResultEffect::class,
            'column' => 'attack_uuid',
            'fields' => ['name', 'formula', 'tags'],
            'required' => ['formula'],
            'results' => [
                self::ALWAYS => 'Always',
                AttackResultEffect::RESULT_MISS => 'Miss',
                AttackResultEffect::RESULT_HIT => 'Hit',
                AttackResultEffect::RESULT_CRIT => 'Critical hit',
            ],
        ],
        'saving_throw' => [
            'model' => SavingThrow::class,
            'effect_model' => SavingThrowEffect::class,
            'result_model' => SavingThrowResultEffect::class,
            'column' => 'saving_throw_uuid',
            'fields' => ['name', 'dc_formula', 'stat', 'tags'],
            'required' => ['dc_formula', 'stat'],
            'results' => [
                self::ALWAYS => 'Always',
                SavingThrowResultEffect::RESULT_FAILURE => 'Failure',
                SavingThrowResultEffect::RESULT_SUCCESS => 'Success',
            ],
        ],
        'check' => [
            'model' => Check::class,
            'effect_model' => CheckEffect::class,
            'result_model' => CheckResultEffect::class,
            'column' => 'check_uuid',
            'fields' => ['check', 'tags'],
            'required' => ['check'],
            'results' => [
                self::ALWAYS => 'Always',
                CheckResultEffect::RESULT_FAILURE => 'Failure',
                CheckResultEffect::RESULT_SUCCESS => 'Success',
            ],
        ],
        'opposed_check' => [
            'model' => OpposedCheck::class,
            'effect_model' => OpposedCheckEffect::class,
            'result_model' => OpposedCheckResultEffect::class,
            'column' => 'opposed_check_uuid',
            'fields' => ['initiator_check_formula', 'opposer_check_formula', 'tags'],
            'required' => ['initiator_check_formula', 'opposer_check_formula'],
            'results' => [
                self::ALWAYS => 'Always',
                OpposedCheckResultEffect::RESULT_FAILURE => 'Failure',
                OpposedCheckResultEffect::RESULT_SUCCESS => 'Success',
            ],
        ],
    ];

    /** The fields of rolls that are named, which fall back to the name of the action */
    private const array NAMED = ['attack', 'saving_throw'];

    //| Validation

    /**
     * Checks the effects of an action as given in a request
     * @param mixed $effects The effects of the action
     * @param callable(string): bool $isAction Whether an action can be triggered by the given key or uuid
     * @param bool $isReaction Whether the action is a reaction, which can change the roll that triggered it
     * @return string|null What is wrong with them, or null when they are valid
     */
    public function validate(mixed $effects, callable $isAction, bool $isReaction = false): ?string
    {
        $count = 0;
        return $this->validateList($effects, $isAction, $isReaction, false, 1, $count);
    }

    private function validateList(mixed $effects, callable $isAction, bool $isReaction, bool $isSaved, int $depth, int &$count): ?string
    {
        if ($effects === null) {
            return null;
        }
        if (!is_array($effects) || !array_is_list($effects)) {
            return 'Effects must be a list';
        }
        if ($effects !== [] && $depth > self::MAX_DEPTH) {
            return 'Effects can branch at most ' . self::MAX_DEPTH . ' levels deep';
        }

        // Halving the damage twice would read as a quarter, which isn't what it does
        $halves = array_filter($effects, fn (mixed $effect) => is_array($effect) && ($effect['kind'] ?? null) === self::HALF_DAMAGE);
        if (count($halves) > 1) {
            return 'A successful saving throw can only halve the damage once';
        }

        foreach ($effects as $effect) {
            if (++$count > self::MAX_EFFECTS) {
                return 'An action can have at most ' . self::MAX_EFFECTS . ' effects';
            }
            $error = $this->validateEffect($effect, $isAction, $isReaction, $isSaved, $depth, $count);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private function validateEffect(mixed $effect, callable $isAction, bool $isReaction, bool $isSaved, int $depth, int &$count): ?string
    {
        if (!is_array($effect)) {
            return 'Every effect must be an object';
        }

        $kind = $effect['kind'] ?? null;
        $text = fn (string $field, bool $required, int $max = 255) => $this->validateText($effect[$field] ?? null, $field, $required, $max);

        if ($kind === self::DAMAGE || $kind === self::HEAL) {
            if (($error = $text('formula', true)) !== null) {
                return $error;
            }
            if ($kind === self::DAMAGE) {
                // Damage without an element is true damage
                $element = (string) ($effect['element'] ?? '');
                if ($element !== '' && array_diff(explode(',', $element), Elements::all()) !== []) {
                    return 'The elements of damage must be known elements';
                }
            }
            return null;
        }

        if ($kind === self::CONDITION) {
            return $this->validateCondition($effect);
        }

        if ($kind === self::TRIGGER) {
            $action = $effect['action'] ?? null;
            return is_string($action) && $isAction($action) ? null : 'A triggered action must be an existing action';
        }

        if ($kind === self::MODIFY_ROLL) {
            return $isReaction ? $this->validateModifier($effect) : 'Only reactions can change the roll that triggered them';
        }

        if ($kind === self::HALF_DAMAGE) {
            return $isSaved ? null : 'Half damage can only be an effect of a successful saving throw';
        }

        $config = is_string($kind) ? self::ROLLS[$kind] ?? null : null;
        if ($config === null) {
            return 'Unknown kind of effect';
        }

        foreach ($config['fields'] as $field) {
            $max = $field === 'name' ? 64 : 255;
            if (($error = $text($field, in_array($field, $config['required'], true), $max)) !== null) {
                return $error;
            }
        }

        $results = $effect['results'] ?? [];
        if (!is_array($results)) {
            return 'The results of a roll must be an object';
        }
        foreach ($results as $type => $effects) {
            if (!array_key_exists((int) $type, $config['results'])) {
                return 'Unknown result of a roll';
            }
            $saved = $kind === self::SAVING_THROW && (int) $type === SavingThrowResultEffect::RESULT_SUCCESS;
            if (($error = $this->validateList($effects, $isAction, $isReaction, $saved, $depth + 1, $count)) !== null) {
                return $error;
            }
        }

        return null;
    }

    private function validateCondition(array $effect): ?string
    {
        if (!in_array($effect['condition'] ?? null, Conditions::all(), true)) {
            return 'A condition must be a known condition';
        }

        $duration = filter_var($effect['duration'] ?? null, FILTER_VALIDATE_INT);
        if ($duration === false || $duration < ConditionEffect::UNTIL_REMOVED || $duration > ConditionEffect::HOURS) {
            return 'A condition must last for a known duration';
        }

        if (in_array($duration, ConditionEffect::COUNTED_DURATIONS, true)) {
            $amount = filter_var($effect['duration_amount'] ?? null, FILTER_VALIDATE_INT);
            if ($amount === false || $amount < 1 || $amount > ConditionEffect::MAX_AMOUNT) {
                return 'A condition lasting a number of rounds, minutes or hours needs a number from 1 to ' . ConditionEffect::MAX_AMOUNT;
            }
        }

        return null;
    }

    private function validateModifier(array $effect): ?string
    {
        $modifier = $effect['modifier'] ?? null;
        if (!is_string($modifier) || !array_key_exists($modifier, ReactionModifierEffect::MODIFIERS)) {
            return 'A change to a roll must be a known change';
        }

        $needs = ReactionModifierEffect::MODIFIERS[$modifier];
        if ($needs === 'formula') {
            return $this->validateText($effect['formula'] ?? null, 'formula', true, 255);
        }
        if ($needs === 'percent') {
            $amount = filter_var($effect['amount'] ?? null, FILTER_VALIDATE_INT);
            return $amount === false || $amount < 1 || $amount > 100 ? 'Damage can be reduced by 1 to 100 percent' : null;
        }
        if ($needs === 'resistance') {
            $amount = filter_var($effect['amount'] ?? null, FILTER_VALIDATE_INT);
            $max = ReactionModifierEffect::MAX_STAGES;
            if ($amount === false || $amount === 0 || abs($amount) > $max) {
                return "A resistance change needs a number of stages from -$max to $max, other than 0";
            }
            $element = (string) ($effect['element'] ?? '');
            return $element !== '' && !in_array($element, Elements::all(), true) ? 'The element of a resistance change must be a known element' : null;
        }
        return null;
    }

    private function validateText(mixed $value, string $field, bool $required, int $max): ?string
    {
        $label = str_replace('_', ' ', $field);
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $required ? "Every roll and effect needs its $label filled in" : null;
        }
        if (!is_string($value) && !is_numeric($value)) {
            return "The $label of an effect must be text";
        }
        return mb_strlen((string) $value) > $max ? "The $label of an effect can be at most $max characters" : null;
    }

    //| Saving

    /**
     * Replaces what an action does by the given effects. The effects it had are removed first
     * @param Action $action The saved action
     * @param array $effects The effects as given in the request, which are valid
     * @param array<string, string> $actions The uuids of the actions that can be triggered, by the key they are given by
     */
    public function save(Action $action, array $effects, array $actions): void
    {
        $this->clear($action);

        foreach (array_values($effects) as $position => $data) {
            $link = new ActionEffect();
            $link->action_uuid = $action->uuid;
            $link->effect_uuid = $this->createEffect($action, $data, $position, $actions)->uuid;
            $link->save();
        }
    }

    /**
     * Removes every effect of an action, along with the rolls they make and the effects of those
     * @param Action $action The action
     */
    public function clear(Action $action): void
    {
        $effects = [];
        $rolls = [];
        $level = ActionEffect::where('action_uuid', $action->uuid)->pluck('effect_uuid')->all();
        while ($level !== []) {
            $effects = array_merge($effects, $level);

            $next = [];
            foreach (self::ROLLS as $kind => $config) {
                $uuids = $config['effect_model']::whereIn('effect_uuid', $level)->pluck($config['column'])->all();
                $rolls[$kind] = array_merge($rolls[$kind] ?? [], $uuids);
                $next = array_merge($next, $config['result_model']::whereIn($config['column'], $uuids)->pluck('effect_uuid')->all());
            }
            $level = array_diff($next, $effects);
        }

        // The links to the rolls and effects are removed along with them
        foreach ($rolls as $kind => $uuids) {
            self::ROLLS[$kind]['model']::whereIn('uuid', $uuids)->delete();
        }
        Effect::whereIn('uuid', $effects)->delete();
    }

    /**
     * Creates an effect, along with the roll it makes and the effects of that
     * @param Action $action The action the effect belongs to
     * @param array $data The effect as given in the request
     * @param int $position The order of the effect among the effects it is listed with
     * @param array<string, string> $actions The uuids of the actions that can be triggered, by their key
     * @return Effect The created effect
     */
    private function createEffect(Action $action, array $data, int $position, array $actions): Effect
    {
        $effect = new Effect();
        $effect->position = $position;
        $effect->save();

        $kind = $data['kind'];
        if ($kind === self::DAMAGE) {
            $damage = new DamageEffect();
            $damage->effect_uuid = $effect->uuid;
            $damage->formula = trim((string) $data['formula']);
            // Empty for true damage
            $damage->element = (string) ($data['element'] ?? '');
            $damage->save();
        } elseif ($kind === self::HEAL) {
            $heal = new HealEffect();
            $heal->effect_uuid = $effect->uuid;
            $heal->formula = trim((string) $data['formula']);
            $heal->save();
        } elseif ($kind === self::CONDITION) {
            $condition = new ConditionEffect();
            $condition->effect_uuid = $effect->uuid;
            $condition->condition = $data['condition'];
            $condition->duration = (int) $data['duration'];
            $condition->duration_amount = in_array($condition->duration, ConditionEffect::COUNTED_DURATIONS, true)
                ? (int) $data['duration_amount'] : null;
            $condition->save();
        } elseif ($kind === self::TRIGGER) {
            $trigger = new TriggerActionEffect();
            $trigger->effect_uuid = $effect->uuid;
            $trigger->action_uuid = $actions[$data['action']] ?? $data['action'];
            $trigger->save();
        } elseif ($kind === self::MODIFY_ROLL) {
            $modifier = new ReactionModifierEffect();
            $modifier->effect_uuid = $effect->uuid;
            $modifier->modifier = $data['modifier'];
            $needs = ReactionModifierEffect::MODIFIERS[$modifier->modifier];
            $modifier->formula = $needs === 'formula' ? trim((string) $data['formula']) : null;
            $modifier->amount = $needs === 'percent' || $needs === 'resistance' ? (int) $data['amount'] : null;
            $element = (string) ($data['element'] ?? '');
            $modifier->element = $needs === 'resistance' && $element !== '' ? $element : null;
            $modifier->save();
        } elseif ($kind === self::HALF_DAMAGE) {
            $half = new HalfDamageEffect();
            $half->effect_uuid = $effect->uuid;
            $half->save();
        } else {
            $this->createRoll($action, $effect, $kind, $data, $actions);
        }

        return $effect;
    }

    /**
     * Creates the roll an effect makes, and the effects of each of its results
     */
    private function createRoll(Action $action, Effect $effect, string $kind, array $data, array $actions): void
    {
        $config = self::ROLLS[$kind];
        $roll = new $config['model']();
        foreach ($config['fields'] as $field) {
            $value = trim((string) ($data[$field] ?? ''));
            $roll->{$field} = $value === '' ? null : $value;
        }
        if (in_array($kind, self::NAMED, true) && $roll->name === null) {
            $roll->name = $action->name;
        }
        $roll->save();

        $link = new $config['effect_model']();
        $link->effect_uuid = $effect->uuid;
        $link->{$config['column']} = $roll->uuid;
        $link->save();

        foreach ($data['results'] ?? [] as $type => $effects) {
            foreach (array_values($effects ?? []) as $position => $child) {
                $result = new $config['result_model']();
                $result->{$config['column']} = $roll->uuid;
                $result->effect_uuid = $this->createEffect($action, $child, $position, $actions)->uuid;
                $result->result_type = (int) $type;
                $result->save();
            }
        }
    }

    //| Describing

    /**
     * Describes what every action does
     * @param string[] $actionUuids The uuids of the actions
     * @return array<string, array> The effects of each action by its uuid, each of which is described as it is saved
     */
    public function describe(array $actionUuids): array
    {
        $roots = ActionEffect::whereIn('action_uuid', $actionUuids)->get()->groupBy('action_uuid');

        // Every effect is loaded level by level, and the tree is put together afterwards
        $nodes = [];
        $children = [];
        $level = $roots->flatten()->pluck('effect_uuid')->all();
        while ($level !== []) {
            $next = $this->loadLevel($level, $nodes, $children);
            $level = array_values(array_diff($next, array_keys($nodes)));
        }

        $positions = Effect::whereIn('uuid', array_keys($nodes))->pluck('position', 'uuid')->all();

        $described = [];
        foreach ($actionUuids as $uuid) {
            $described[$uuid] = $this->buildList(
                $roots->get($uuid, collect())->pluck('effect_uuid')->all(), $nodes, $children, $positions, 0);
        }

        return $described;
    }

    /**
     * Loads a level of effects as what they do, without the effects of their results
     * @param string[] $uuids The uuids of the effects
     * @param array<string, array> $nodes The loaded effects by uuid, which those of this level are added to
     * @param array<string, array<string, string[]>> $children The uuids of the effects of each result of a roll, by the
     * uuid of the effect making the roll
     * @return string[] The uuids of the effects of the results of the rolls in this level
     */
    private function loadLevel(array $uuids, array &$nodes, array &$children): array
    {
        foreach (DamageEffect::whereIn('effect_uuid', $uuids)->get() as $damage) {
            $nodes[$damage->effect_uuid] = ['kind' => self::DAMAGE, 'formula' => $damage->formula, 'element' => $damage->element];
        }
        foreach (HealEffect::whereIn('effect_uuid', $uuids)->get() as $heal) {
            $nodes[$heal->effect_uuid] = ['kind' => self::HEAL, 'formula' => $heal->formula];
        }
        foreach (ConditionEffect::whereIn('effect_uuid', $uuids)->get() as $condition) {
            $nodes[$condition->effect_uuid] = [
                'kind' => self::CONDITION,
                'condition' => $condition->condition,
                'duration' => $condition->duration,
                'duration_amount' => $condition->duration_amount,
            ];
        }
        foreach (TriggerActionEffect::whereIn('effect_uuid', $uuids)->get() as $trigger) {
            $nodes[$trigger->effect_uuid] = ['kind' => self::TRIGGER, 'action' => $trigger->action_uuid];
        }
        foreach (ReactionModifierEffect::whereIn('effect_uuid', $uuids)->get() as $modifier) {
            $nodes[$modifier->effect_uuid] = [
                'kind' => self::MODIFY_ROLL,
                'modifier' => $modifier->modifier,
                'formula' => $modifier->formula ?? '',
                'element' => $modifier->element ?? '',
                'amount' => $modifier->amount,
            ];
        }
        foreach (HalfDamageEffect::whereIn('effect_uuid', $uuids)->pluck('effect_uuid') as $uuid) {
            $nodes[$uuid] = ['kind' => self::HALF_DAMAGE];
        }

        $next = [];
        foreach (self::ROLLS as $kind => $config) {
            $links = $config['effect_model']::whereIn('effect_uuid', $uuids)->get();
            if ($links->isEmpty()) {
                continue;
            }

            $rollUuids = $links->pluck($config['column'])->all();
            $rolls = $config['model']::whereIn('uuid', $rollUuids)->get()->keyBy('uuid');
            $results = $config['result_model']::whereIn($config['column'], $rollUuids)->get()->groupBy($config['column']);

            foreach ($links as $link) {
                $roll = $rolls->get($link->{$config['column']});
                if ($roll === null) {
                    continue;
                }

                $node = ['kind' => $kind];
                foreach ($config['fields'] as $field) {
                    $node[$field] = $roll->{$field} ?? '';
                }
                $nodes[$link->effect_uuid] = $node;

                // Only results with effects are listed, as the others are left out when editing as well
                $children[$link->effect_uuid] = [];
                foreach ($results->get($roll->uuid, collect()) as $result) {
                    $children[$link->effect_uuid][(string) $result->result_type][] = $result->effect_uuid;
                    $next[] = $result->effect_uuid;
                }
            }
        }

        return $next;
    }

    /**
     * Puts loaded effects together into a list, ordered by their position, along with the effects of their results
     */
    private function buildList(array $uuids, array $nodes, array $children, array $positions, int $depth): array
    {
        // Effects whose specifics are gone, such as one triggering an action that was removed, are left out
        $uuids = array_values(array_filter($uuids, fn (string $uuid) => isset($nodes[$uuid])));
        usort($uuids, fn (string $a, string $b) => ($positions[$a] ?? 0) <=> ($positions[$b] ?? 0));

        return array_map(function (string $uuid) use ($nodes, $children, $positions, $depth) {
            $node = $nodes[$uuid];
            if (isset($children[$uuid])) {
                // An object, so results are keyed by their type even when the types run from 0 up
                $node['results'] = (object) ($depth >= self::MAX_DEPTH ? [] : array_map(
                    fn (array $list) => $this->buildList($list, $nodes, $children, $positions, $depth + 1),
                    $children[$uuid],
                ));
            }
            return $node;
        }, $uuids);
    }
}
