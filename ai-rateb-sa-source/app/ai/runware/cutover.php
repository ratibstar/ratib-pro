<?php
declare(strict_types=1);

/**
 * RATEB AI — permanent customer cutover switch.
 *
 * When active (default), customer-facing generation entry points must use the
 * Runware gateway only. Legacy external AI providers have been permanently removed.
 *
 * Emergency rollback: RATEB_RUNWARE_CUSTOMER_CUTOVER=0 (explicit off only).
 * Voice (RATEB native) and Moyasar are never subject to this switch.
 */

function rateb_runware_customer_cutover_active(): bool
{
    $raw = getenv('RATEB_RUNWARE_CUSTOMER_CUTOVER');
    if ($raw === false) {
        return true;
    }
    $v = strtolower(trim((string) $raw));
    if ($v === '') {
        return true;
    }
    return !in_array($v, ['0', 'false', 'off', 'no'], true);
}

/**
 * Customer-facing unavailable message (no vendor brands).
 */
function rateb_runware_customer_unavailable_public(string $code = ''): string
{
    $ar = function_exists('ui_language') && ui_language() === 'ar';
    return match ($code) {
        'model_unverified', 'invalid_air_id', 'unknown_model', 'ceiling_unset' => $ar
            ? 'هذه الخدمة غير جاهزة حالياً.'
            : 'This service is not available yet.',
        'voice_reserved' => $ar
            ? 'هذا الطلب ليس مسار تحويل النص إلى كلام عبر Runware.'
            : 'This voice alias is not a Runware TTS request.',
        'unsupported_language' => $ar
            ? 'لغة الكلام غير مدعومة.'
            : 'The speech language is not supported.',
        'invalid_voice' => $ar
            ? 'إعدادات الصوت غير صالحة.'
            : 'The voice settings are invalid.',
        'invalid_audio' => $ar
            ? 'ملف الصوت الناتج غير صالح.'
            : 'The generated audio file is invalid.',
        'missing_text' => $ar
            ? 'نص التعليق الصوتي مطلوب.'
            : 'Voice-over text is required.',
        'tenant_required' => $ar
            ? 'يلزم تسجيل الدخول.'
            : 'Authentication required.',
        'daily_cap_exceeded' => $ar
            ? 'تم بلوغ حد الاستخدام اليومي.'
            : 'Daily usage limit reached.',
        'over_ceiling' => $ar
            ? 'الطلب يتجاوز حدود السلامة.'
            : 'Request exceeds safety limits.',
        default => $ar
            ? 'الخدمة غير متاحة مؤقتاً.'
            : 'Service temporarily unavailable.',
    };
}
