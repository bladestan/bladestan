@foreach (['a'] as $item)
    @include('context.loop')
    @include('context.loop-wrong-type')
@endforeach
@include('context.loop')
