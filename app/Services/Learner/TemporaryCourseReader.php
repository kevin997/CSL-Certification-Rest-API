<?php

declare(strict_types=1);

namespace App\Services\Learner;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A narrow read-only projection for outage grants. Never serialize a lesson,
 * activity, order, enrollment, user or device model in this reader.
 */
final readonly class TemporaryCourseReader
{
    public function __construct(private TemporaryCourseAccess $grants) {}

    /** Resolve only inside the signed, exact pilot origin. Never accept a course selector from the reader. */
    public function readBound(int $space, string $host, string $reference, string $secret, int $now): ?array
    {
        $course = DB::table('temporary_course_access')->where('reference', $reference)
            ->where('environment_id', $space)->where('host', $host)->value('course_id');

        return $course === null ? null : $this->read($space, $host, $reference, (int) $course, $secret, $now);
    }

    /** @return array{title: string, items: list<array{title: string, text: string}>}|null */
    public function read(int $space, string $host, string $reference, int $course, string $browserSecret, int $now): ?array
    {
        // Shared credentials and normal learner APIs are intentionally not used.
        if (! $this->grants->allowsRead($space, $host, $reference, $course, $browserSecret, $now)) {
            return null;
        }

        $scope = DB::table('courses as c')->join('templates as t', 't.id', '=', 'c.template_id')
            ->where('c.id', $course)->where('c.environment_id', $space)->where('t.environment_id', $space)
            ->where('c.status', 'published')->where('t.status', 'published')
            ->whereNull('c.deleted_at')->whereNull('t.deleted_at');

        $title = (clone $scope)->value('c.title');
        if (! is_string($title)) {
            return null;
        }

        $items = $scope->join('blocks as b', 'b.template_id', '=', 't.id')
            ->join('activities as a', 'a.block_id', '=', 'b.id')
            ->join('text_contents as x', 'x.activity_id', '=', 'a.id')
            ->where('a.content_type', \App\Models\TextContent::class)->whereColumn('a.content_id', 'x.id')
            ->where('b.status', 'published')->where('a.status', 'published')
            ->where('a.type', 'text')->where('x.format', 'plain')
            ->whereNull('b.deleted_at')->whereNull('a.deleted_at')->whereNull('x.deleted_at')
            ->where(fn (Builder $q) => $q->whereNull('a.conditions')->orWhereIn('a.conditions', ['{}', '[]']))
            ->where(fn (Builder $q) => $q->whereNull('a.settings')->orWhereIn('a.settings', ['{}', '[]']))
            ->orderBy('b.order')->orderBy('b.id')->orderBy('a.order')->orderBy('a.id')->limit(50)
            ->get(['a.title', 'x.content'])
            ->filter(fn ($row) => is_string($row->content) && mb_strlen($row->content) <= 12000)
            ->map(fn ($row) => ['title' => (string) $row->title, 'text' => $row->content])
            ->values()->all();

        // The UI must render these strings as text, never as HTML, links or embeds.
        return ['title' => $title, 'items' => $items];
    }
}
