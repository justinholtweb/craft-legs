<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Twig;

use Illuminate\Support\HtmlString;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The `legs` filter and function.
 *
 * `{{ 'prices'|legs }}`, `{{ entry.spec|legs }}`, `{{ legs('prices', { paginate: true }) }}` —
 * all three land on the same renderer, so a template author never has to know whether they are
 * holding a handle, an element or an inline grid. Blade's `@legs(...)` is the same call.
 */
class Extension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('legs', $this->render(...), ['is_safe' => ['html']]),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('legs', $this->render(...), ['is_safe' => ['html']]),
        ];
    }

    /** @param array<string, mixed> $options */
    public function render(mixed $value, array $options = []): HtmlString
    {
        return app(LegsVariable::class)->render($value, $options);
    }
}
