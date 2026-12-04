<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Block;
use App\Models\VideoContent;
use App\Support\RichMetadata;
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
}
