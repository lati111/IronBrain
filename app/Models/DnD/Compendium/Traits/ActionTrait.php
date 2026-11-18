<?php

namespace App\Models\DnD\Compendium\Traits;

use App\Models\DnD\Compendium\Interfaces\AbstractTrait;

/**
 * @inheritDoc
 * @property string action_uuid The uuid of the action to add to the trait
 */

class ActionTrait extends AbstractTrait
{
    /** { @inheritdoc } */
    protected $table = 'compendium__action_trait';
}
