<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Models;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use JsonSerializable;
use JustinHoltWeb\Legs\Services\Renderer;
use Stringable;

/**
 * The value of a Legs field in *inline* mode: a grid that belongs to the element it is on, with
 * no library entry behind it.
 *
 * Deliberately shaped like the Table element from a template's point of view — `.render()`,
 * `.data`, `.options` — so `{{ entry.spec.render() }}` and `{{ craft.legs.render('prices') }}`
 * are the same sentence, and switching a field from inline to reference does not rewrite
 * anybody's templates. `Htmlable`, so `{{ $entry->spec }}` renders it in Blade too.
 */
class InlineTable implements Htmlable, JsonSerializable, Stringable
{
    public function __construct(
        public TableData $data,
        public RenderOptions $options,
        public ?string $caption = null,
    ) {}

    /** @param array<string, mixed>|null $config */
    public static function fromArray(?array $config): self
    {
        return new self(
            TableData::fromArray(is_array($config['data'] ?? null) ? $config['data'] : null),
            RenderOptions::fromArray(is_array($config['options'] ?? null) ? $config['options'] : null),
            is_string($config['caption'] ?? null) && $config['caption'] !== '' ? $config['caption'] : null,
        );
    }

    public static function fromJson(?string $json): self
    {
        $decoded = $json ? json_decode($json, true) : null;

        return self::fromArray(is_array($decoded) ? $decoded : null);
    }

    /** @param array<string, mixed> $overrides */
    public function render(array $overrides = []): HtmlString
    {
        $options = $overrides
            ? RenderOptions::fromArray(array_merge($this->options->toArray(), $overrides))
            : $this->options;

        return app(Renderer::class)->renderData($this->data, $options, [
            'caption' => $this->caption,
        ]);
    }

    public function toHtml(): string
    {
        return $this->render()->toHtml();
    }

    public function __toString(): string
    {
        return $this->toHtml();
    }

    public function isEmpty(): bool
    {
        return $this->data->isEmpty();
    }

    /** @return array{data: array<string, mixed>, options: array<string, mixed>, caption: ?string} */
    public function toArray(): array
    {
        return [
            'data' => $this->data->toArray(),
            'options' => $this->options->toArray(),
            'caption' => $this->caption,
        ];
    }

    /** @return array{data: array<string, mixed>, options: array<string, mixed>, caption: ?string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Cell text, for the search index. */
    public function getSearchKeywords(): string
    {
        $words = [];

        foreach ($this->data->cells as $row) {
            foreach ($row as $cell) {
                $words[] = strip_tags($cell);
            }
        }

        return implode(' ', $words);
    }
}
