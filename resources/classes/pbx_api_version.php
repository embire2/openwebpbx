<?php

/** Developer contract version. Additive revisions keep the /api/v2 base path. */
final class pbx_api_version {
    public const VERSION = '2.2.0';
    public const HEADER = 'X-OpenWebPBX-API-Version';

    public static function info(): array {
        return [
            'api_version' => self::VERSION,
            'software_version' => pbx_updates::version(),
            'base_path' => '/api/v2',
            'documentation' => pbx_paths::url().'/api-docs',
            'changelog' => pbx_paths::url().'/api-docs#api-changelog',
        ];
    }
}
