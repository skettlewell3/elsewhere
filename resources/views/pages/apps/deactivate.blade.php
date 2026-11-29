@extends('layouts.app')

@section('title', 'Deactivate ' . $app->name)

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

                <h1>Deactivate {{ $app->name }}</h1>

                @if($app->description)
                    <p class="app-enrolment__description">
                        {{ $app->description }}
                    </p>
                @endif
            </header>

            <div class="app-enrolment__confirmation">
                <h2>Deactivate your app profile?</h2>

                <p>
                    You are about to deactivate your
                    {{ $app->name }} profile.
                </p>

                <p>
                    You will lose access to {{ $app->name }}
                    until you choose to reactivate your profile.
                </p>

                <p>
                    Your existing profile, predictions, scores
                    and historical game records will be preserved.
                </p>

                <p>
                    Your Elsewhere account will remain active,
                    and you can continue using other connected
                    applications.
                </p>

                <p>
                    You can reactivate your {{ $app->name }}
                    profile later through Elsewhere's Discover page.
                </p>

                <div class="app-enrolment__actions">
                    <form
                        method="POST"
                        action="{{ route('apps.deactivate.store', $app) }}"
                    >
                        @csrf

                        <button
                            type="submit"
                            class="app-enrolment__submit"
                        >
                            Confirm deactivation
                        </button>
                    </form>

                    <a
                        href="{{ route('discover') }}"
                        class="app-enrolment__cancel"
                    >
                        Keep my profile active
                    </a>
                </div>
            </div>
        </div>
    </section>
@endsection
