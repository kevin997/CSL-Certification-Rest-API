<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\VideoContentController;
use App\Models\Activity;
use App\Models\Block;
use App\Models\VideoContent;
use App\Support\RichMetadata;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RichLearningMetadataTest extends TestCase
{
    public function test_formatting_is_serialized_without_attributes_or_active_content(): void
    {
        $this->assertSame('<strong>École</strong><em>suite</em>', RichMetadata::sanitize('<b onclick="alert(1)">École</b><img src=x onerror=alert(1)><script>bad()</script><i>suite</i>', true));
        $this->assertSame('<p>Apprendre<br>ensuite</p><ul><li><u>Réviser</u></li></ul><blockquote><s>Passé</s></blockquote>',
            RichMetadata::sanitize('<p style="color:red">Apprendre<br>ensuite</p><ul><li><u>Réviser</u></li></ul><blockquote><del>Passé</del></blockquote><svg><text>bad</text></svg>', false));
        $this->assertSame('&lt;img src=x&gt;', RichMetadata::sanitize('&lt;img src=x&gt;', false));
        $this->assertNull(RichMetadata::sanitize('<img src=x><iframe>bad</iframe>', false));
    }

    public function test_descriptions_keep_only_safe_links_when_sanitized_and_saved(): void
    {
        $source = '<p><a href="https://example.com/guide?lang=fr&amp;page=1" target="_blank" style="color:red"><b>Guide</b></a></p>';
        $safe = '<p><a href="https://example.com/guide?lang=fr&amp;page=1"><strong>Guide</strong></a></p>';
        foreach ([Activity::class, Block::class, VideoContent::class] as $model) {
            $object = new $model(['title' => 'Guide', 'description' => 'Guide', 'title_html' => $source, 'description_html' => $source]);
            $this->assertSame($safe, $object->description_html);
            $this->assertSame('<strong>Guide</strong>', $object->title_html);
        }
        foreach (['/guide', '//example.com', 'data:text/plain,no', 'https:///example.com', 'https://user@example.com', 'https://example.com/a b'] as $href) {
            $this->assertSame('<p>Guide</p>', RichMetadata::sanitize('<p><a href="'.$href.'">Guide</a></p>', false));
        }
    }

    public function test_all_three_models_keep_plain_compatibility_and_clear_stale_formatting(): void
    {
        foreach ([Activity::class, Block::class, VideoContent::class] as $model) {
            $content = new $model(['title' => 'Title', 'description' => 'Description']);
            $this->assertNull($content->title_html);
            $content->fill(['title_html' => '<b>Title</b>', 'description_html' => '<p>Description</p>']);
            $this->assertSame('Title', $content->title);
            $this->assertSame('Description', $content->description);
            $this->assertSame('<strong>Title</strong>', $content->title_html);
            $content->fill(['title' => 'Title']);
            $this->assertSame('<strong>Title</strong>', $content->title_html);
            $content->fill(['title' => 'New title']);
            $this->assertNull($content->title_html);
            $content->fill(['description_html' => null]);
            $this->assertNull($content->description_html);
            $this->assertSame('Description', $content->description);
        }
    }

    public function test_video_metadata_distinguishes_clear_from_omission(): void
    {
        $controller = app(VideoContentController::class);
        $payload = new \ReflectionMethod($controller, 'videoDataFromPayload');
        $activity = new Activity(['title' => 'Activity title']);
        $video = new VideoContent(['title' => 'Custom title', 'description' => 'Old', 'description_html' => '<b>Old</b>']);

        $omitted = $payload->invoke($controller, ['sort_order' => 1], $activity, $video);
        $this->assertSame('Custom title', $omitted['title']);
        $this->assertArrayNotHasKey('description', $omitted);
        $video->fill($omitted);
        $this->assertSame('Old', $video->description);
        $this->assertSame('<strong>Old</strong>', $video->description_html);

        $clear = $payload->invoke($controller, ['title' => null, 'description' => null, 'description_html' => null], $activity, $video);
        $this->assertSame('Activity title', $clear['title']);
        $this->assertArrayHasKey('description', $clear);
        $video->fill($clear);
        $this->assertNull($video->description);
        $this->assertNull($video->description_html);
    }

    public function test_additive_migration_repairs_partial_schema_and_can_be_retried(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $schema = Schema::getFacadeRoot();
        foreach (['activities', 'blocks', 'video_contents'] as $table) {
            $schema->create($table, function ($blueprint) use ($table) {
                $blueprint->id();
                $blueprint->string('title');
                if ($table === 'activities') {
                    $blueprint->text('title_html')->nullable();
                }
            });
            DB::table($table)->insert(['title' => 'Legacy']);
        }
        $migration = require database_path('migrations/2026_12_04_090000_add_rich_metadata_to_learning_content.php');
        $migration->up();
        $migration->up();
        foreach (['activities', 'blocks', 'video_contents'] as $table) {
            $row = DB::table($table)->first();
            $this->assertSame('Legacy', $row->title);
            $this->assertNull($row->title_html);
            $this->assertNull($row->description_html);
        }
    }
}
