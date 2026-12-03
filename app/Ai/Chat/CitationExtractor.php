<?php

namespace App\Ai\Chat;

use App\Models\Page;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * Derives the citation list of an assistant turn from the content tools it
 * actually consulted: pages read in full via get_page, and the snippets
 * search_content returned. Works on live streamed tool results and on the
 * tool results the conversation store persisted (inside `steps`), so the SSE `citations`
 * event and the history endpoint always agree.
 *
 * Parsing leans on the tools' own stable output markers (get_page's trailing
 * "slug:" line, search_content's "(slug: …)" result lines) rather than on
 * model output, so a citation is never hallucinated.
 */
class CitationExtractor
{
    /** Keep the citation strip readable — full pages first, then snippets. */
    private const MAX_CITATIONS = 6;

    /**
     * @param  list<ToolResult>  $toolResults
     * @return list<array{title: string, slug: string, heading: string|null}>
     */
    public function extract(array $toolResults): array
    {
        $citations = [];

        foreach ($toolResults as $result) {
            if ($result->name === 'get_page') {
                $citations = [...$citations, ...$this->fromGetPage($result)];
            }
        }

        foreach ($toolResults as $result) {
            if ($result->name === 'search_content') {
                $citations = [...$citations, ...$this->fromSearchContent($result)];
            }
        }

        $unique = [];

        foreach ($citations as $citation) {
            $key = $citation['slug'].'|'.($citation['heading'] ?? '');

            if (! isset($unique[$key])) {
                $unique[$key] = $citation;
            }
        }

        return array_slice(array_values($unique), 0, self::MAX_CITATIONS);
    }

    /**
     * As extract(), but from the `steps` a stored assistant message carries
     * (laravel/ai 1.x): one entry per model round trip, each tool result
     * folded onto the call that produced it. A call still awaiting its
     * result (a pause) carries no `result` key and is skipped.
     *
     * @param  array<int, mixed>  $steps
     * @return list<array{title: string, slug: string, heading: string|null}>
     */
    public function extractFromSteps(array $steps): array
    {
        $results = [];

        foreach ($steps as $step) {
            foreach (is_array($step) && is_array($step['tool_calls'] ?? null) ? $step['tool_calls'] : [] as $call) {
                if (is_array($call) && isset($call['id'], $call['name']) && array_key_exists('result', $call)) {
                    $results[] = ToolResult::fromArray($call);
                }
            }
        }

        return $this->extract($results);
    }

    /**
     * A successful get_page result ends with a "---" footer whose last line
     * is "slug: {slug}" (an optional freshness-date line sits in between);
     * resolve the page title from the database (the tool only serves
     * AI-visible pages, which may be hidden from the site nav).
     *
     * @return list<array{title: string, slug: string, heading: string|null}>
     */
    private function fromGetPage(ToolResult $result): array
    {
        $text = $this->resultText($result);

        if ($text === null || preg_match('/\n---\n(?:[^\n]+\n)?slug: (\S+)\s*$/u', $text, $matches) !== 1) {
            return [];
        }

        $title = Page::query()
            ->visibleToAi()
            ->where('slug', $matches[1])
            ->value('title');

        if ($title === null) {
            return [];
        }

        return [['title' => (string) $title, 'slug' => $matches[1], 'heading' => null]];
    }

    /**
     * search_content result lines look like "1. Title — Heading (slug: /x)"
     * (the heading part is optional).
     *
     * @return list<array{title: string, slug: string, heading: string|null}>
     */
    private function fromSearchContent(ToolResult $result): array
    {
        $text = $this->resultText($result);

        if ($text === null) {
            return [];
        }

        preg_match_all('/^\d+\.\s+(.+?)\s+\(slug:\s*([^)\s]+)\)\s*$/mu', $text, $matches, PREG_SET_ORDER);

        $citations = [];

        foreach ($matches as $match) {
            [$title, $heading] = array_pad(explode(' — ', $match[1], 2), 2, null);

            $citations[] = [
                'title' => trim((string) $title),
                'slug' => $match[2],
                'heading' => $heading !== null ? trim($heading) : null,
            ];
        }

        return $citations;
    }

    private function resultText(ToolResult $result): ?string
    {
        $text = $result->result;

        if ($text instanceof \Stringable) {
            $text = (string) $text;
        }

        return is_string($text) ? $text : null;
    }
}
