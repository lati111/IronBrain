<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\GuestPhase;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\GuestPreset;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Support\Facades\DB;

class GuestlistFillService
{
    /** The most customers of one preset that arrive together when a day is filled */
    public const int MAX_GROUP_SIZE = 6;

    /** The rarity of the rarest preset, which is the least likely to be picked */
    public const int MAX_RARITY = 10;

    /**
     * Suggests random guests for each phase of a day. Customers are drawn from the presets that can be in the phase,
     * the rarer a preset the less often. The customers of a preset in a phase are then split into random groups
     * @param Restaurant $restaurant The restaurant
     * @param array<string, array{min: int, max: int}> $ranges How many customers to suggest, keyed by phase
     * @return array<int, array{phase: string, preset_uuid: string, quantity: int}> The guests to add, in phase order
     */
    public function suggest(Restaurant $restaurant, array $ranges): array
    {
        $presets = GuestPreset::where('restaurant_uuid', $restaurant->uuid)->get();

        $suggestion = [];
        foreach (GuestPhase::all() as $phase) {
            if (!isset($ranges[$phase])) continue;

            $candidates = $presets->filter(fn (GuestPreset $preset) => $preset->phases === null || in_array($phase, $preset->phases))->values();
            if ($candidates->isEmpty()) continue;

            $customers = [];
            for ($count = random_int((int) $ranges[$phase]['min'], (int) $ranges[$phase]['max']); $count > 0; $count--) {
                $uuid = $this->draw($candidates->all())->uuid;
                $customers[$uuid] = ($customers[$uuid] ?? 0) + 1;
            }

            foreach ($customers as $uuid => $total) {
                foreach ($this->split($total) as $quantity) {
                    $suggestion[] = ['phase' => $phase, 'preset_uuid' => $uuid, 'quantity' => $quantity];
                }
            }
        }

        return $suggestion;
    }

    /**
     * Adds random guests to a day. Several customers arriving together are put in a group of their own
     * @param Restaurant $restaurant The restaurant
     * @param string $date The day, as Y-m-d
     * @param array<int, array{phase: string, preset_uuid: string, quantity: int}> $entries The guests to add
     */
    public function fill(Restaurant $restaurant, string $date, array $entries): void
    {
        DB::transaction(function () use ($restaurant, $date, $entries) {
            foreach ($entries as $entry) {
                $guest = new Guest();
                $guest->restaurant_uuid = $restaurant->uuid;
                $guest->date = $date;
                $guest->phase = $entry['phase'];
                $guest->preset_uuid = $entry['preset_uuid'];
                $guest->quantity = (int) $entry['quantity'];

                if ($guest->quantity > 1) {
                    $group = new GuestGroup();
                    $group->restaurant_uuid = $restaurant->uuid;
                    $group->date = $date;
                    $group->phase = $entry['phase'];
                    $group->save();

                    $guest->group_uuid = $group->uuid;
                }
                $guest->save();
            }
        });
    }

    /**
     * Draws a preset, where each is as likely as how far its rarity is from the rarest
     * @param GuestPreset[] $presets The presets to draw from
     * @return GuestPreset The preset
     */
    private function draw(array $presets): GuestPreset
    {
        $weights = array_map(fn (GuestPreset $preset) => self::MAX_RARITY + 1 - $preset->rarity, $presets);

        $roll = random_int(1, array_sum($weights));
        foreach ($presets as $index => $preset) {
            $roll -= $weights[$index];
            if ($roll <= 0) return $preset;
        }

        return end($presets);
    }

    /**
     * Splits customers of one preset into groups of random sizes
     * @param int $total How many customers there are
     * @return int[] The size of each group
     */
    private function split(int $total): array
    {
        $sizes = [];
        while ($total > 0) {
            $size = random_int(1, min($total, self::MAX_GROUP_SIZE));
            $sizes[] = $size;
            $total -= $size;
        }

        return $sizes;
    }
}
