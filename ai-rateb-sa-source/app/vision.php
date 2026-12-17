<?php
declare(strict_types=1);

/**
 * Vision analysis — legacy Cloudflare Workers AI removed.
 * Runware vision is not wired; returns null (idea upload continues without vision).
 */

function rateb_vision_provider(): ?string
{
    return null;
}

/** @return array{account_id:string,token:string,model:string} */
function rateb_vision_config(): array
{
    return ['account_id' => '', 'token' => '', 'model' => ''];
}

function rateb_vision_analyze(string $bytes, string $mime): ?array
{
    unset($bytes, $mime);
    return null;
}
