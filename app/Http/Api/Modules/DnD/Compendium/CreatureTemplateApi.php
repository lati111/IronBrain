<?php
namespace App\Http\Api\Modules\DnD\Compendium;

use App\Models\DnD\Compendium\CreatureTemplate;
use App\Models\DnD\Compendium\CreatureTemplateResistance;
use App\Models\DnD\Compendium\StatblockCreatureTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The creature templates of the compendium, which give the creatures that have them their type and resistances
 */
class CreatureTemplateApi extends AbstractCompendiumApi
{
    /**
     * Creates a creature template. Its code is made from its name
     * @param Request $request The request parameters as given by Laravel
     * @return JsonResponse The code of the template and the updated compendium state in JSON format
     */
    public function createTemplate(Request $request): JsonResponse
    {
        return $this->saveTemplate($request, null);
    }

    /**
     * Updates a creature template. Every field is required, as the page always sends the template whole
     * @param Request $request The request parameters as given by Laravel
     * @param string $template_code The code of the template
     * @return JsonResponse The code of the template and the updated compendium state in JSON format
     */
    public function editTemplate(Request $request, string $template_code): JsonResponse
    {
        return $this->saveTemplate($request, $template_code);
    }

    /**
     * Whether a creature with the template also has another major type, which making the template major would double
     */
    private function wouldShareMajorType(CreatureTemplate $template): bool
    {
        $majors = CreatureTemplate::where('type_rank', CreatureTemplate::MAJOR)->where('code', '!=', $template->code)->pluck('code');

        return StatblockCreatureTemplate::where('creature_template', $template->code)
            ->whereIn('statblock_uuid', StatblockCreatureTemplate::whereIn('creature_template', $majors)->select('statblock_uuid'))
            ->exists();
    }

    /**
     * Creates or updates a creature template from the request. Its resistances are replaced by the ones given
     * @param string|null $template_code The code of the template to update, or null to create one
     */
    private function saveTemplate(Request $request, ?string $template_code): JsonResponse
    {
        $error = $this->validateRequest($request, [
            'name' => 'required|string|max:64',
            'type_rank' => ['nullable', 'string', Rule::in([CreatureTemplate::MAJOR, CreatureTemplate::MINOR])],
        ] + $this->resistanceRules());
        if ($error !== null) {
            return $error;
        }

        if ($template_code !== null) {
            $template = CreatureTemplate::find($template_code);
            if ($template === null) {
                return $this->notFound('Creature template');
            }
        } else {
            $template = new CreatureTemplate();
            $template->code = Str::upper(Str::slug(trim($request->get('name')), '_'));
            if ($template->code === '') {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'The name needs letters or numbers to make a code from');
            }
            if (CreatureTemplate::find($template->code) !== null) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'A creature template with a similar name already exists');
            }
        }

        $rank = $request->filled('type_rank') ? $request->get('type_rank') : null;
        if ($rank === CreatureTemplate::MAJOR && $template_code !== null && $this->wouldShareMajorType($template)) {
            return $this->respond(Response::HTTP_BAD_REQUEST, 'Creatures with this template have another major type, which a creature can only have one of');
        }

        DB::transaction(function () use ($request, $template, $rank) {
            $template->name = trim($request->get('name'));
            $template->type_rank = $rank;
            $template->save();

            CreatureTemplateResistance::where('creature_template', $template->code)->delete();
            foreach ($this->findResistanceModifiers($request->input('resistances', [])) as $modifier) {
                $template->addResistanceModifier($modifier);
            }
        });

        return $this->respondWithState($template_code === null ? Response::HTTP_CREATED : Response::HTTP_OK,
            $template_code === null ? 'Creature template created' : 'Creature template saved', ['code' => $template->code]);
    }
}
