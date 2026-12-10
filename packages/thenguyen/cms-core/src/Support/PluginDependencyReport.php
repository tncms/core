<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support;

/**
 * The result of evaluating a plugin's `requires` declaration. Empty problems =
 * every requirement is met. Never throws; callers refuse when {@see ok()} is false.
 */
final readonly class PluginDependencyReport
{
    /** @param  list<PluginRequirementProblem>  $problems */
    public function __construct(
        public string $slug,
        public array $problems = [],
    ) {}

    public function ok(): bool
    {
        return $this->problems === [];
    }

    /** @return list<string> */
    public function messages(): array
    {
        return array_map(static fn (PluginRequirementProblem $p): string => $p->message, $this->problems);
    }

    /** One human-readable line naming every unmet requirement. */
    public function message(): string
    {
        return $this->ok()
            ? 'All requirements are met.'
            : 'Plugin "'.$this->slug.'" requirements are not met: '.implode('; ', $this->messages()).'.';
    }

    public function withProblem(PluginRequirementProblem $problem): self
    {
        return new self($this->slug, [...$this->problems, $problem]);
    }
}
