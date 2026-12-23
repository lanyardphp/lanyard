<?php

namespace Lanyard\Tests\Fixtures\Internals;

use Lanyard\Tests\Fixtures\Internals\Elsewhere\Hidden as HiddenElsewhere;

/** A public class whose public signature names an internal class every way it can, and where it may. */
final class Shown
{
    public Hidden|int $either = 0;

    /** @var list<Hidden> */
    public array $several = [];

    /** @internal tests read it */
    public ?Hidden $marked = null;

    /** @internal the container builds it */
    public function __construct(private Hidden $hidden) {}

    public function returnsIt(): Hidden
    {
        return $this->hidden;
    }

    public function takesIt(?Hidden $hidden): void {}

    /**
     * @return array<string, list<Hidden>>
     *
     * @throws HiddenFailure when there are none
     */
    public function listsIt(): array
    {
        return $this->several === [] ? throw new HiddenFailure('There are none.') : ['all' => $this->several];
    }

    /** @param  array{first: Hidden, hidden?: int, count: int}  $shape */
    public function shaped(array $shape): string
    {
        return $shape['first']::class;
    }

    /**
     * @param  string  $kind  of Hidden, which a description may name
     * @return string the Hidden one's name
     */
    public function described(string $kind): string
    {
        return $kind;
    }

    /** @return list<HiddenElsewhere> */
    public function aliased(): array
    {
        return [new HiddenElsewhere];
    }

    /** @internal Shown's own */
    public function markedToo(Hidden $hidden): Hidden
    {
        return $hidden;
    }

    protected function hiddenToo(Hidden $hidden): Hidden
    {
        return $hidden;
    }
}
