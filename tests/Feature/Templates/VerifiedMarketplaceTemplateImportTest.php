<?php

namespace Tests\Feature\Templates;

use App\Enums\UserRole;
use App\Models\Activity;
use App\Models\AssignmentContent;
use App\Models\AssignmentCriterion;
use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Models\PurchasedTemplate;
use App\Models\QuizContent;
use App\Models\QuizQuestion;
use App\Models\Template;
use App\Models\TextContent;
use App\Models\User;
use App\Services\Templates\ImportVerifiedMarketplaceTemplate;
use App\Services\Templates\TemplateAccess;
use App\Services\Templates\VerifiedMarketplaceTemplateAccess;
use App\Services\Templates\VerifiedMarketplaceTemplatePurchase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VerifiedMarketplaceTemplateImportTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $buyer;

    private Environment $sourceAcademy;

    private Environment $buyerAcademy;

    private Template $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);
        $this->seller = User::factory()->create(['role' => UserRole::INDIVIDUAL_TEACHER]);
        $this->sourceAcademy = Environment::factory()->create(['id' => 15, 'owner_id' => $this->seller->id]);
        $this->buyerAcademy = Environment::factory()->create([
            'owner_id' => $this->buyer->id, 'primary_domain' => 'buyer-marketplace.example.test',
            'domain_verified_at' => now(), 'is_active' => true,
        ]);
        $this->source = (new Template)->forceFill([
            'title' => 'Atelier fictif', 'description' => 'Support pédagogique original',
            'template_code' => 'FIXTURE', 'environment_id' => $this->sourceAcademy->id,
            'created_by' => $this->seller->id, 'status' => 'published', 'is_public' => false,
            'thumbnail_path' => 'source-only-image',
        ]);
        $this->source->save();
    }

    public function test_only_the_verified_buyer_gets_an_editable_private_copy_in_their_academy(): void
    {
        $lesson = $this->activity('text', 1);
        TextContent::create(['activity_id' => $lesson->id, 'title' => 'Introduction',
            'format' => 'html', 'content' => '<h3>À vous</h3><p>Leçon originale.</p><ul><li><a href="https://www.ets.org/toefl/test-takers/ibt/about/content.html?version=after-jan-2026">Source</a></li></ul>',
            'created_by' => $this->seller->id]);
        $quiz = $this->quiz();
        $exercise = AssignmentContent::create([
            'activity_id' => $this->activity('assignment', 3)->id, 'title' => 'Épreuve',
            'instructions' => 'Justifiez votre décision.', 'instruction_format' => 'plain',
            'submission_type' => 'text', 'max_points' => 10, 'created_by' => $this->seller->id,
        ]);
        $criterion = AssignmentCriterion::create([
            'assignment_content_id' => $exercise->id, 'title' => 'Clarté', 'points' => 10, 'order' => 1,
        ]);

        session()->put('current_environment_id', $this->buyerAcademy->id);
        $this->assertNull(Template::find($this->source->id), 'Ordinary destination scope hides the source.');
        $importer = $this->importer($this->proof());
        $copy = $importer->import($this->buyer, $this->buyerAcademy->id, $this->source->id);

        $this->assertNotSame($this->source->id, $copy->id);
        $this->assertEquals($this->buyerAcademy->id, $copy->environment_id);
        $this->assertEquals($this->buyer->id, $copy->created_by);
        $this->assertSame('draft', $copy->status);
        $this->assertFalse((bool) $copy->is_public);
        $this->assertNull($copy->template_code);
        $this->assertNull($copy->thumbnail_path);

        $activities = $copy->blocks->sole()->activities;
        $this->assertSame(['text', 'quiz', 'assignment'], $activities->map(fn ($a) => $a->type->value)->all());
        $this->assertStringContainsString('Leçon originale.', $activities[0]->textContent->content);
        $this->assertStringContainsString('https://www.ets.org/toefl/test-takers/ibt/about/content.html?version=after-jan-2026', $activities[0]->textContent->content);
        $question = $activities[1]->quizContent->questionsViaPivot()->sole();
        $this->assertNotSame($quiz->questionsViaPivot()->sole()->id, $question->id);
        $this->assertSame($quiz->questionsViaPivot()->sole()->options, $question->options);
        $this->assertFalse($activities[1]->quizContent->show_correct_answers);
        $this->assertNotSame($criterion->id, $activities[2]->assignmentContent->criteria->sole()->id);
        $this->assertEquals(10, $activities[2]->assignmentContent->criteria->sum('points'));

        $acl = app(TemplateAccess::class);
        $this->assertTrue($acl->canWrite($copy, $this->buyer));
        $this->assertFalse($acl->canRead($copy, $this->seller));
        $this->assertFalse($acl->canRead($this->source, $this->buyer));
        $this->assertDatabaseHas('templates', [
            'id' => $this->source->id, 'environment_id' => $this->sourceAcademy->id,
            'created_by' => $this->seller->id, 'template_code' => 'FIXTURE',
            'status' => 'published', 'is_public' => false,
        ]);
        $this->assertSame($copy->id, $importer->import($this->buyer, $this->buyerAcademy->id, $this->source->id)->id);
        $this->assertDatabaseCount('templates', 2);
    }

    public function test_authenticated_sandbox_route_imports_only_from_authoritative_checkout_evidence(): void
    {
        $lesson = $this->activity('text', 1);
        TextContent::create([
            'activity_id' => $lesson->id, 'title' => 'Aperçu', 'format' => 'html',
            'content' => '<p>Contenu pédagogique original.</p>', 'created_by' => $this->seller->id,
        ]);
        $secret = str_repeat('v', 36);
        $providerUrl = 'https://marketplace.example.test/api/internal/marketplace/verified-entitlement';
        $proof = [
            'receipt_id' => 'b03052ea-3d51-401f-8eca-6cb440417971',
            'buyer_id' => $this->buyer->id, 'template_id' => $this->source->id, 'source_academy_id' => 15,
        ];
        config([
            'payments.marketplace.transport_secret' => $secret,
            'payments.marketplace.entitlements_url' => 'https://marketplace.example.test',
            'payments.marketplace.enable_staging_collection' => true,
        ]);
        Http::preventStrayRequests()->fake([$providerUrl => Http::sequence()
            ->push([...$proof, 'buyer_id' => $this->seller->id])
            ->push($proof)->push($proof)]);
        Sanctum::actingAs($this->buyer);
        $url = 'https://buyer-marketplace.example.test/api/marketplace/sandbox/templates/'.$this->source->id.'/import';
        $this->postJson($url, ['receipt_id' => $proof['receipt_id']])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson($url)->assertForbidden();
        $id = $this->postJson($url)->assertOk()->assertJsonPath('status', 'draft')->json('template_id');
        $this->postJson($url)->assertOk()->assertExactJson(['template_id' => $id, 'status' => 'draft']);
        $this->assertDatabaseCount('verified_marketplace_template_imports', 1);
        $this->assertDatabaseHas('templates', [
            'id' => $id, 'environment_id' => $this->buyerAcademy->id, 'created_by' => $this->buyer->id,
            'status' => 'draft', 'is_public' => false,
        ]);
        Http::assertSent(fn (Request $request) => $request->url() === $providerUrl
            && $request->hasHeader('Authorization', 'Bearer '.$secret)
            && $request->data() === ['buyer_id' => $this->buyer->id, 'template_id' => $this->source->id]);
    }

    public function test_legacy_purchase_flag_is_not_a_verified_purchase(): void
    {
        PurchasedTemplate::create([
            'user_id' => $this->buyer->id, 'template_id' => $this->source->id,
            'order_id' => 'legacy', 'source' => 'marketplace', 'purchased_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);
        $this->importer(null)->import($this->buyer, $this->buyerAcademy->id, $this->source->id);
    }

    public function test_buyer_is_not_staff_where_they_are_only_a_learner(): void
    {
        EnvironmentUser::create([
            'environment_id' => $this->sourceAcademy->id, 'user_id' => $this->buyer->id, 'role' => 'learner',
        ]);

        $this->expectException(AuthorizationException::class);
        $this->importer($this->proof())->import($this->buyer, $this->sourceAcademy->id, $this->source->id);
    }

    public function test_evidence_is_bound_to_the_requested_buyer_and_template(): void
    {
        foreach ([
            ['fixture-receipt', $this->seller->id, $this->source->id, $this->sourceAcademy->id],
            ['fixture-receipt', $this->buyer->id, $this->source->id + 100, $this->sourceAcademy->id],
            ['fixture-receipt', $this->buyer->id, $this->source->id, $this->buyerAcademy->id],
        ] as $fields) {
            try {
                $this->importer(new VerifiedMarketplaceTemplatePurchase(...$fields))
                    ->import($this->buyer, $this->buyerAcademy->id, $this->source->id);
                $this->fail('Mismatched evidence authorized import.');
            } catch (AuthorizationException) {
                $this->assertDatabaseCount('templates', 1);
            }
        }
    }

    public function test_unpublished_source_is_not_eligible_even_with_evidence(): void
    {
        $this->source->update(['status' => 'draft']);
        $this->expectException(AuthorizationException::class);
        $this->importer($this->proof())->import($this->buyer, $this->buyerAcademy->id, $this->source->id);
    }

    public function test_source_media_is_denied_and_partial_copy_is_rolled_back(): void
    {
        $lesson = $this->activity('text', 1);
        TextContent::create([
            'activity_id' => $lesson->id, 'title' => 'L1',
            'format' => 'html', 'content' => '<p>Ok.</p>', 'created_by' => $this->seller->id,
        ]);
        $this->activity('video', 2);

        try {
            $this->importer($this->proof())->import($this->buyer, $this->buyerAcademy->id, $this->source->id);
            $this->fail('Nonportable activity imported.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('templates', 1);
            $this->assertDatabaseCount('activities', 2);
            $this->assertDatabaseCount('text_contents', 1);
        }
    }

    public function test_source_academy_links_are_not_portable(): void
    {
        TextContent::create([
            'activity_id' => $this->activity('text', 1)->id, 'title' => 'L1',
            'format' => 'html', 'content' => '<p><a href="https://academy-one.example/lesson">Internal link</a></p>',
            'created_by' => $this->seller->id,
        ]);

        $this->expectException(ValidationException::class);
        $this->importer($this->proof())->import($this->buyer, $this->buyerAcademy->id, $this->source->id);
    }

    public function test_purchased_quiz_may_not_copy_questions_from_a_different_quiz(): void
    {
        $quiz = $this->quiz();
        $otherQuiz = QuizContent::create([
            'activity_id' => $this->activity('quiz', 3)->id, 'title' => 'Other quiz', 'created_by' => $this->seller->id,
        ]);
        $otherQuiz->questionsViaPivot()->attach($quiz->questionsViaPivot()->sole()->id, ['order' => 1]);

        $this->expectException(ValidationException::class);
        $this->importer($this->proof())->import($this->buyer, $this->buyerAcademy->id, $this->source->id);
    }

    private function activity(string $type, int $order): Activity
    {
        $block = $this->source->blocks()->first() ?? $this->source->blocks()->create([
            'title' => 'Module', 'status' => 'active', 'created_by' => $this->seller->id, 'order' => 1,
        ]);

        return $block->activities()->create([
            'title' => 'Activité '.$order, 'type' => $type, 'order' => $order,
            'status' => 'active', 'created_by' => $this->seller->id,
        ]);
    }

    private function quiz(): QuizContent
    {
        $quiz = QuizContent::create([
            'activity_id' => $this->activity('quiz', 2)->id, 'title' => 'Quiz',
            'show_correct_answers' => false, 'passing_score' => 70,
            'instructions' => 'Choisissez une réponse.', 'instruction_format' => 'plain',
            'created_by' => $this->seller->id,
        ]);
        $question = QuizQuestion::create([
            'quiz_content_id' => $quiz->id, 'title' => 'Choix', 'question' => 'Quelle option ?',
            'question_text' => 'Quelle option ?', 'question_type' => 'multiple_choice',
            'options' => [['text' => 'Une', 'is_correct' => true], ['text' => 'Deux', 'is_correct' => false]],
            'explanation' => 'Explication courte.', 'order' => 1, 'created_by' => $this->seller->id,
            'instruction_format' => 'plain',
        ]);
        $quiz->questionsViaPivot()->attach($question->id, ['order' => 1]);

        return $quiz;
    }

    private function proof(): VerifiedMarketplaceTemplatePurchase
    {
        return new VerifiedMarketplaceTemplatePurchase('fixture-receipt', $this->buyer->id, $this->source->id, $this->sourceAcademy->id);
    }

    private function importer(?VerifiedMarketplaceTemplatePurchase $proof): ImportVerifiedMarketplaceTemplate
    {
        return new ImportVerifiedMarketplaceTemplate(new class($proof) implements VerifiedMarketplaceTemplateAccess
        {
            public function __construct(private ?VerifiedMarketplaceTemplatePurchase $proof) {}

            public function findFor(int $buyerId, int $templateId): ?VerifiedMarketplaceTemplatePurchase
            {
                return $this->proof;
            }
        });
    }
}
