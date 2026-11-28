<?php

namespace App\Services\Templates;

use App\Models\Activity;
use App\Models\AssignmentContent;
use App\Models\AssignmentCriterion;
use App\Models\Block;
use App\Models\Environment;
use App\Models\QuizContent;
use App\Models\QuizQuestion;
use App\Models\Template;
use App\Models\TextContent;
use App\Models\User;
use App\Scopes\EnvironmentScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Private import of the initial portable Marketplace curriculum types only. */
final class ImportVerifiedMarketplaceTemplate
{
    public function __construct(
        private readonly VerifiedMarketplaceTemplateAccess $access,
        private readonly PortableMarketplaceHtml $html = new PortableMarketplaceHtml,
    ) {}

    /**
     * Call only with the authenticated account and destination resolved by the
     * host/tenancy middleware. No public route or payment adapter in this phase.
     */
    public function import(User $authenticatedBuyer, int $destinationAcademyId, int $sourceTemplateId): Template
    {
        $buyerId = (int) $authenticatedBuyer->getAuthIdentifier();
        if ($buyerId < 1 || $sourceTemplateId < 1 || $destinationAcademyId < 1
            || ! $authenticatedBuyer->isStaffIn($destinationAcademyId)
            || ! Environment::query()->whereKey($destinationAcademyId)->exists()
        ) {
            $this->forbidden();
        }

        $purchase = $this->access->findFor($buyerId, $sourceTemplateId);
        if (! $purchase
            || $purchase->buyerId !== $buyerId
            || $purchase->templateId !== $sourceTemplateId
            || $purchase->sourceAcademyId < 1
            || trim($purchase->receiptId) === '' || strlen($purchase->receiptId) > 128
        ) {
            $this->forbidden();
        }

        return DB::transaction(function () use ($buyerId, $destinationAcademyId, $sourceTemplateId, $purchase) {
            // Serialize imports for the same buyer before checking the de-dup record.
            $buyer = User::query()->lockForUpdate()->find($buyerId);
            if (! $buyer?->isStaffIn($destinationAcademyId)
                || ! Environment::query()->whereKey($destinationAcademyId)->exists()
            ) {
                $this->forbidden();
            }

            $key = [
                'buyer_id' => $buyerId,
                'source_template_id' => $sourceTemplateId,
                'destination_environment_id' => $destinationAcademyId,
            ];
            $imports = DB::table('verified_marketplace_template_imports');
            $previous = (clone $imports)->where($key)->first();
            if ($previous) {
                // Require the previous copy to still belong to this buyer and
                // this academy, never accept a stale/moved/deleted row.
                $copy = Template::withoutGlobalScope(EnvironmentScope::class)
                    ->where('created_by', $buyerId)
                    ->where('environment_id', $destinationAcademyId)
                    ->find($previous->imported_template_id);
                if ($copy) {
                    return $copy;
                }

                throw ValidationException::withMessages(['template' => 'The previous import is no longer available in this academy.']);
            }

            // This is the only foreign-template lookup. Preserve soft-deletes
            // and require a specific verified ID + source academy + publication.
            $source = Template::withoutGlobalScope(EnvironmentScope::class)
                ->where('environment_id', $purchase->sourceAcademyId)
                ->where('status', 'published')
                ->find($sourceTemplateId);
            if (! $source) {
                $this->forbidden();
            }

            $copy = $this->save(new Template, [
                'title' => $this->plain($source->title),
                'description' => $this->plain($source->description),
                'created_by' => $buyerId,
                'environment_id' => $destinationAcademyId,
                'status' => 'draft',
                'is_public' => false,
                'team_id' => null,
                'template_code' => null,
                'thumbnail_path' => null,
            ]);
            $this->copyBlocks($source, $copy, $buyerId);
            $imports->insert($key + [
                'imported_template_id' => $copy->id,
                'receipt_id' => $purchase->receiptId,
                'created_at' => now(),
            ]);

            return $copy;
        }, 3);
    }

    private function copyBlocks(Template $source, Template $target, int $buyerId): void
    {
        $blocks = $source->blocks()->orderBy('id')->get();
        if ($blocks->isEmpty()) {
            $this->unsupported();
        }

        foreach ($blocks as $block) {
            $new = $this->save(new Block, [
                'template_id' => $target->id,
                'title' => $this->plain($block->title),
                'description' => $this->plain($block->description),
                'order' => $block->order,
                'status' => $block->status,
                'created_by' => $buyerId,
            ] + $this->legacyRequired($block));
            $activities = $block->activities()->orderBy('id')->get();
            if ($activities->isEmpty()) {
                $this->unsupported();
            }
            foreach ($activities as $activity) {
                $this->copyActivity($activity, $new, $buyerId);
            }
        }
    }

    private function copyActivity(Activity $source, Block $targetBlock, int $buyerId): void
    {
        $type = $source->type->value;
        if (! in_array($type, ['text', 'quiz', 'assignment'], true)
            || ! empty($source->conditions) || ! empty($source->settings)
            || ! empty($source->learning_objectives)
        ) {
            $this->unsupported();
        }

        $target = $this->save(new Activity, [
            'block_id' => $targetBlock->id,
            'title' => $this->plain($source->title),
            'description' => $this->plain($source->description),
            'type' => $type,
            'order' => $source->order,
            'status' => $source->status,
            'created_by' => $buyerId,
        ] + $this->legacyRequired($source));

        $content = match ($type) {
            'text' => $this->copyText($source, $target, $buyerId),
            'quiz' => $this->copyQuiz($source, $target, $buyerId),
            'assignment' => $this->copyAssignment($source, $target, $buyerId),
        };
        $target->content()->associate($content)->save();
    }

    private function copyText(Activity $source, Activity $target, int $buyerId): TextContent
    {
        $text = $this->oneContent($source->textContent());
        $content = match ($text->format) {
            'html' => $this->html->copy($text->content),
            'plain' => $this->plain($text->content),
            default => $this->unsupported(),
        };

        return $this->save(new TextContent, $this->titleAndDescription($text) + [
            'activity_id' => $target->id,
            'created_by' => $buyerId,
            'format' => $text->format,
            'content' => $content,
        ]);
    }

    private function copyQuiz(Activity $source, Activity $target, int $buyerId): QuizContent
    {
        $quiz = $this->oneContent($source->quizContent());
        $questions = $quiz->questionsViaPivot()->get();
        if ($quiz->audio_media_asset_id || ! empty($quiz->getAttribute('questions'))
            || $quiz->instruction_format !== 'plain'
            || $quiz->prevent_tab_switching || $quiz->fullscreen_required || $quiz->disable_right_click || $quiz->disable_copy_paste
            || $questions->isEmpty() || $questions->count() !== $quiz->questions()->count()
        ) {
            $this->unsupported();
        }

        $copy = $this->save(new QuizContent, $this->titleAndDescription($quiz) + [
            'activity_id' => $target->id,
            'created_by' => $buyerId,
            'instructions' => $this->plain($quiz->instructions),
            'instruction_format' => 'plain',
            'time_limit' => $quiz->time_limit,
            'max_attempts' => $quiz->max_attempts,
            'passing_score' => $quiz->passing_score,
            'randomize_questions' => $quiz->randomize_questions,
            'show_correct_answers' => $quiz->show_correct_answers,
        ]);
        foreach ($questions as $question) {
            if ((int) $question->quiz_content_id !== (int) $quiz->id
                || $question->question_type !== 'multiple_choice'
                || ! in_array($question->stimulus_type, [null, 'none'], true)
                || $question->stimulus_media_asset_id || $question->image_url
                || ! empty($question->blanks) || ! empty($question->matrix_options)
                || $question->instruction_format !== 'plain' || $question->options()->exists()
            ) {
                $this->unsupported();
            }

            $options = $question->options;
            if (! is_array($options) || ! array_is_list($options) || count($options) < 2) {
                $this->unsupported();
            }
            $clean = [];
            foreach ($options as $option) {
                if (! is_array($option) || count($option) !== 2 || ! isset($option['text'], $option['is_correct'])
                    || ! is_string($option['text']) || ! is_bool($option['is_correct'])
                ) {
                    $this->unsupported();
                }
                $clean[] = ['text' => $this->plain($option['text']), 'is_correct' => $option['is_correct']];
            }
            if (count(array_filter($clean, fn ($option) => $option['is_correct'])) !== 1) {
                $this->unsupported();
            }

            $new = $this->save(new QuizQuestion, [
                'quiz_content_id' => $copy->id,
                'created_by' => $buyerId,
                'question_type' => 'multiple_choice',
                'title' => $this->plain($question->title),
                'question' => $this->plain($question->question),
                'question_text' => $this->plain($question->question_text),
                'explanation' => $this->plain($question->explanation),
                'instructions' => $this->plain($question->instructions),
                'instruction_format' => 'plain',
                'options' => $clean,
                'points' => $question->points,
                'is_scorable' => $question->is_scorable,
                'order' => $question->order,
            ]);
            $copy->questionsViaPivot()->attach($new->id, ['order' => $question->pivot->order]);
        }

        return $copy;
    }

    private function copyAssignment(Activity $source, Activity $target, int $buyerId): AssignmentContent
    {
        $assignment = $this->oneContent($source->assignmentContent());
        if ($assignment->instruction_format !== 'plain' || $assignment->submission_type !== 'text'
            || ! empty($assignment->fillable_pdf) || ! empty($assignment->resource_files)
            || $assignment->due_date
        ) {
            $this->unsupported();
        }

        $copy = $this->save(new AssignmentContent, $this->titleAndDescription($assignment) + [
            'activity_id' => $target->id,
            'created_by' => $buyerId,
            'instructions' => $this->plain($assignment->instructions),
            'instruction_format' => 'plain',
            'submission_type' => 'text',
            'max_points' => $assignment->max_points,
            'passing_score' => $assignment->passing_score,
            'max_attempts' => $assignment->max_attempts,
            'allow_late_submissions' => $assignment->allow_late_submissions,
            'late_submission_penalty' => $assignment->late_submission_penalty,
            'enable_feedback' => $assignment->enable_feedback,
        ]);
        foreach ($assignment->criteria as $criterion) {
            $this->save(new AssignmentCriterion, $this->titleAndDescription($criterion) + [
                'assignment_content_id' => $copy->id,
                'points' => $criterion->points,
                'order' => $criterion->order,
            ]);
        }

        return $copy;
    }

    /**
     * @template T of Model
     *
     * @param  HasOne<T, *>  $relation
     * @return T
     */
    private function oneContent(HasOne $relation): Model
    {
        $rows = $relation->limit(2)->get();
        if ($rows->count() !== 1) {
            $this->unsupported();
        }

        return $rows->first();
    }

    private function legacyRequired(Model $source): array
    {
        // Fresh installs and upgraded academies may have different legacy columns.
        return array_intersect_key($source->getAttributes(), ['is_required' => true]);
    }

    private function titleAndDescription(Model $source): array
    {
        return [
            'title' => $this->plain($source->title),
            'description' => $this->plain($source->description),
        ];
    }

    private function plain(?string $text): ?string
    {
        if ($text !== null && strip_tags($text) !== $text) {
            $this->unsupported();
        }

        return $text;
    }

    /**
     * @template T of Model
     *
     * @param  T  $row
     * @return T
     */
    private function save(Model $row, array $attributes): Model
    {
        $row->forceFill($attributes)->save();

        return $row;
    }

    private function forbidden(): never
    {
        throw new AuthorizationException('This Marketplace template is not available for import.');
    }

    private function unsupported(): never
    {
        throw ValidationException::withMessages(['template' => 'The template contains content that cannot be imported.']);
    }
}
