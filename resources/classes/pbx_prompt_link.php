<?php

class pbx_prompt_link {
    // The worker owns narration for the whole installation. A user who
    // cannot manage Greetings must not fall back to a legacy provider.
    public static function managed(): bool {
        return (bool)database::new()->db->query("select to_regclass('v_pbx_greetings') is not null")->fetchColumn();
    }

    public static function available(): bool {
        static $available;
        if ($available === null) {
            try {
                $available = (new pbx_greetings)->installed();
            } catch (Throwable) {
                $available = false;
            }
        }
        return $available;
    }

    public static function render(string $category, string $target = '', string $label = 'Type a prompt'): string {
        if (!self::available()) {
            return '';
        }
        $query = ['source' => 'text', 'category' => $category];
        if (preg_match('/^[0-9]{2,10}$/D', $target)) {
            $query['target'] = $target;
        }
        return '<p><a href="'.escape(PROJECT_PATH.'/app/pbx_greetings/?'.http_build_query($query)).'" target="_blank" rel="noopener">'.escape($label).' <small>(opens in a new tab)</small></a></p>';
    }
}
