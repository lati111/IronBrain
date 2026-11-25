<?php

namespace App\Http\Controllers\Modules\DnD\Compendium;

use App\Enum\DnD\Compendium\Conditions;
use App\Enum\DnD\Compendium\Elements;
use App\Enum\DnD\Compendium\ReactionTriggers;
use App\Enum\DnD\Compendium\Variables;
use App\Http\Controllers\Controller;
use App\Models\DnD\Compendium\Statblock;
use Illuminate\View\View;

class StatblockController extends Controller
{
    public function showStatblock(): View
    {
        return view('modules.dnd.compendium.test', $this->getBaseVariables());
    }

    public function getData() {
        $data = Statblock::select()
            ->with([
                'actions',
                'resistances',
                'proficiencies',
                'statModifiers',
                'rollModifiers',
                'resources',
            ])->first();

        return response()->json($data, 200);
    }

    /**
     * Shows the compendium, where creatures are browsed and edited on a single page. Its state is loaded through the
     * compendium API
     * @return View The compendium page
     */
    public function overview(): View
    {
        return view('modules.dnd.compendium.compendium', array_merge($this->getBaseVariables(), [
            'sizes' => Statblock::SIZES,
            'abilities' => Statblock::ABILITIES,
            'speeds' => Statblock::SPEEDS,
            'elements' => Elements::all(),
            'conditions' => Conditions::all(),
            'reactionTriggers' => ReactionTriggers::all(),
            'variables' => Variables::all(),
        ]));
    }
}
