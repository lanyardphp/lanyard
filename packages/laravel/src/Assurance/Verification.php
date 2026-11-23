<?php

namespace Lanyard\Laravel\Assurance;

use Lanyard\Laravel\Category;
use Lanyard\Laravel\Proof;

/** A proof, and when it was made (a Unix time on Laravel's clock), as a host session keeps it. */
final readonly class Verification
{
    public function __construct(public Proof $proof, public int $at) {}

    /** @param  array{method: string, categories: list<string>, phishing_resistant: bool, device_bound: bool, attested: bool, at: int}  $stored */
    public static function fromArray(array $stored): self
    {
        return new self(new Proof(
            method: $stored['method'],
            categories: array_map(Category::from(...), $stored['categories']),
            phishingResistant: $stored['phishing_resistant'],
            deviceBound: $stored['device_bound'],
            attested: $stored['attested'],
        ), $stored['at']);
    }

    /**
     * The categories these verifications proved between them, each once.
     *
     * @param  list<self>  $verifications
     * @return list<string>
     */
    public static function categoriesIn(array $verifications): array
    {
        return array_values(array_unique(array_merge(...array_map(
            fn (self $verification) => array_map(fn (Category $category) => $category->value, $verification->proof->categories),
            $verifications,
        ))));
    }

    /** @return array{method: string, categories: list<string>, phishing_resistant: bool, device_bound: bool, attested: bool, at: int} */
    public function toArray(): array
    {
        return [
            'method' => $this->proof->method,
            'categories' => array_map(fn (Category $category) => $category->value, $this->proof->categories),
            'phishing_resistant' => $this->proof->phishingResistant,
            'device_bound' => $this->proof->deviceBound,
            'attested' => $this->proof->attested,
            'at' => $this->at,
        ];
    }
}
