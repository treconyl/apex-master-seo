@extends(config('apexseo.preview_layout'))
@section(config('apexseo.preview_section', 'content'))
    <article>
        <h1>{{ $previewData['title'] }}</h1>
        @if (! empty($previewData['image']))<img src="{{ $previewData['image'] }}" alt="" style="max-width:100%">@endif
        {!! $previewData['content'] !!}
    </article>
@endsection
