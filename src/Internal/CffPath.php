<?php

declare(strict_types=1);

namespace OpenTypeShaper\Internal;

/**
 * State of a charstring run in CffExtents: the current point, the bounds of the drawn path, and the run's progress
 *
 * @internal
 */
final class CffPath
{
    public float $x = 0.0;
    public float $y = 0.0;
    /** a contour is open (a moveto alone draws nothing) */
    public bool $open = false;
    /** @var ?array{0: float, 1: float, 2: float, 3: float} [min x, min y, max x, max y] */
    public ?array $bounds = null;
    public int $stems = 0;
    public bool $width = false;
    public bool $err = false;
    public bool $done = false;
    public int $depth = 0;

    /** Extends the bounds to a point */
    public function update(float $x, float $y): void
    {
        $b = $this->bounds;
        $this->bounds = $b === null
            ? [$x, $y, $x, $y]
            : [min($b[0], $x), min($b[1], $y), max($b[2], $x), max($b[3], $y)];
    }

    /** Moves the current point; a new contour starts at the next drawing operator */
    public function moveto(int|float $dx, int|float $dy): void
    {
        $this->open = false;
        $this->x += $dx;
        $this->y += $dy;
    }

    /** A line by a relative offset */
    public function line(int|float $dx, int|float $dy): void
    {
        if (!$this->open) {
            $this->open = true;
            $this->update($this->x, $this->y);
        }
        $this->x += $dx;
        $this->y += $dy;
        $this->update($this->x, $this->y);
    }

    /** A cubic curve by three relative offsets (two control points, the end point), which all extend the bounds */
    public function curve(int|float $a, int|float $b, int|float $c, int|float $d, int|float $e, int|float $f): void
    {
        if (!$this->open) {
            $this->open = true;
            $this->update($this->x, $this->y);
        }
        $x1 = $this->x + $a;
        $y1 = $this->y + $b;
        $x2 = $x1 + $c;
        $y2 = $y1 + $d;
        $x3 = $x2 + $e;
        $y3 = $y2 + $f;
        $this->update($x1, $y1);
        $this->update($x2, $y2);
        $this->x = $x3;
        $this->y = $y3;
        $this->update($x3, $y3);
    }
}
