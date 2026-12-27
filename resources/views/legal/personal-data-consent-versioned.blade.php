{{--
    NOV-PUBLIC-LEGAL-01 S1B-RT-PREP-01: verified inquiry-consent page. Not wired to any route.
    $consentTitle and the "html" of every entry of $consentBlocks must be safe HTML: they are the only values
    inserted without escaping. The page response component passes slot markers here and fills in the escaped values
    of the verified loader after rendering. Element names are fixed here, never taken from data.
--}}
@extends('layouts.main')

@php
    // Htmlable, so that the title, the section and the breadcrumb do not escape it a second time.
    $verifiedTitle = new \Illuminate\Support\HtmlString($consentTitle);
@endphp

@section('title', new \Illuminate\Support\HtmlString($consentTitle . ' | avilona.ru'))
@section('meta_description', 'Согласие на обработку персональных данных при заполнении форм обратной связи на сайте туристической фирмы Авилона.')

@section('content')
    <main>
        <div class="container">
            @include('includes.e2-breadcrumb', ['items' => [
                ['label' => 'Главная', 'url' => route('home.index')],
                ['label' => $verifiedTitle, 'url' => null],
            ]])

            <section class="e2-page-hero" aria-labelledby="e2-page-hero-title">
                <h1 id="e2-page-hero-title" class="e2-page-hero__title">{{ $verifiedTitle }}</h1>
            </section>

            <div class="e2-prose e2-legal-prose">
                @foreach ($consentBlocks as $block)
                    @if ($block['tag'] === 'h2')
                        <h2>{!! $block['html'] !!}</h2>
                    @elseif ($block['tag'] === 'p')
                        <p>{!! $block['html'] !!}</p>
                    @else
                        @php
                            // Never skip a block: a partial legal text must not be shown.
                            throw new \UnexpectedValueException('unsupported consent block');
                        @endphp
                    @endif
                @endforeach
            </div>
        </div>
    </main>
@endsection
