<!DOCTYPE html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{ $previewData['meta_title'] ?? $previewData['title'] }}</title>
<meta name="description" content="{{ $previewData['meta_description'] ?? '' }}">
</head><body style="max-width:760px;margin:2rem auto;padding:0 1rem;font-family:system-ui,sans-serif;line-height:1.6">
<article>
    <h1>{{ $previewData['title'] }}</h1>
    @if (! empty($previewData['image']))<img src="{{ $previewData['image'] }}" alt="" style="max-width:100%">@endif
    {!! $previewData['content'] !!}
</article>
</body></html>
