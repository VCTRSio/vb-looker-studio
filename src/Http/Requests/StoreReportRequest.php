<?php

namespace Vctrs\Plugins\VbLookerStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreReportRequest extends FormRequest
{
    // T2B-15 / WEB-5: tighten the regex past the bare prefix the audit flagged.
    // Real Looker Studio / Data Studio embed URLs follow:
    //   https://{datastudio|lookerstudio}.google.com/embed/reporting/<reportId>/page/<pageId>[?query]
    // where reportId is 20+ chars of base64url-ish and pageId is alphanumeric.
    // The previous regex (just the prefix) accepted anything after, including a
    // path-traversal `/../` segment or a query string carrying tenant-foreign
    // report IDs. Ported verbatim from the Next.js core
    // (packages/plugins/looker-studio/router.ts LOOKER_STUDIO_EMBED_RE).
    public const EMBED_URL_PATTERN = '#^https://(?:lookerstudio|datastudio)\.google\.com/embed/reporting/[A-Za-z0-9_-]{20,}/page/[A-Za-z0-9_-]+/?(?:\?.*)?$#';

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:200',
            'embedUrl' => ['required', 'url', 'max:1000', 'regex:'.self::EMBED_URL_PATTERN],
            'description' => 'nullable|string|max:2000',
            'category' => 'nullable|string|max:100',
            'displayOrder' => 'nullable|integer|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'embedUrl.regex' => 'Invalid URL. Must be a Looker Studio / Data Studio embed link starting with https://datastudio.google.com/embed/reporting/ or https://lookerstudio.google.com/embed/reporting/',
        ];
    }
}
