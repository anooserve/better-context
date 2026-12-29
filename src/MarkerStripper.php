<?php

namespace Anooserve\BetterContext;

/**
 * Stateful marker stripper for streamed text. Markers can split across
 * deltas ("§1" then "§ echo"), so a trailing incomplete marker is held
 * back until the next delta (or flush) completes it.
 */
class MarkerStripper
{
    protected string $buffer = '';

    public function push(string $delta): string
    {
        $this->buffer .= $delta;

        $lastMarker = strrpos($this->buffer, '§');

        if ($lastMarker !== false && preg_match('/^§\d*$/', substr($this->buffer, $lastMarker))
            && ! preg_match('/§\d+§$/', $this->buffer)) {
            $held = substr($this->buffer, $lastMarker);
            $emitted = substr($this->buffer, 0, $lastMarker);
            $this->buffer = $held;

            return Tagger::stripAllMarkers($emitted);
        }

        $out = Tagger::stripAllMarkers($this->buffer);
        $this->buffer = '';

        return $out;
    }

    public function flush(): string
    {
        $out = Tagger::stripAllMarkers($this->buffer);
        $this->buffer = '';

        return $out;
    }
}
