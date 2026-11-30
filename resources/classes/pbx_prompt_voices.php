<?php

/** The available narrator keys are shared with the native greeting worker. */
final class pbx_prompt_voices {
    public const DEFAULT = 'keoma';

    public static function all(): array {
        static $voices = null;
        if ($voices === null) {
            $voices = json_decode(file_get_contents(__DIR__.'/pbx_prompt_voices.json'), true, 16, JSON_THROW_ON_ERROR);
        }
        return $voices;
    }
}
