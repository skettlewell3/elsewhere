@extends('layouts.app')

@section('title', 'Reactivate ' . $app->name)

@section('content')
    <section class="app-enrolment">
        <div class="app-enrolment__content">
            <a
                href="{{ route('discover') }}"
                class="app-enrolment__back"
            >
                &larr; Back to Discover
            </a>

            <header class="app-enrolment__header">
                @if($app->category)
                    <p class="app-enrolment__category">
                        {{ $app->category }}
                    </p>
                @endif

                <h1>Reactivate {{ $app->name }}</h1>

                @if($app->description)
                    <p class="app-enrolment__description">
                        {{ $app->description }}
                    </p>
                @endif
            </header>

            <div class="app-enrolment__confirmation">
                <h2>Restore your app profile</h2>

                <p>
                    Your {{ $app->name }} profile is currently
                    deactivated.
                </p>

                <p>
                    Reactivating will restore access to your
                    existing profile, including your historical
                    predictions, scores and game records.
                </p>

                <p>
                    You will continue using your existing
                    Elsewhere account. A new application profile
                    will not be created.
                </p>

                <div class="app-enrolment__actions">
                    <form
                        method="POST"
                        action="{{ route('apps.reactivate.store', $app) }}"
                    >
                        @csrf

                        <button
                            type="submit"
                            class="app-enrolment__submit"
                        >
                            Confirm reactivation
                        </button>
                    </form>

                    <a
                        href="{{ route('discover') }}"
                        class="app-enrolment__cancel"
                    >
                        Cancel
                    </a>
                </div>
            </div>
        </div>
    </section>
@endsection
