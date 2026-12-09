<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>Password Recovery | Elsewhere</title>

        @vite(['resources/css/app.css'])
    </head>

    <body class="theme-default mode-dark">
        <main>
            <section class="auth-page">
                <div class="auth-page-container">

                    <div class="auth-page-header">
                        <h1>Please try again</h1>

                        <p>
                            Another recovery request may still be
                            processing. Please allow a moment before
                            continuing.
                        </p>
                    </div>

                    <div class="auth-page-form">

                        <div class="auth-page-notice" role="alert">
                            We couldn't process this request right now.
                            Return to password recovery to continue.
                        </div>

                        <div class="auth-page-footer">
                            <a href="{{ $retryUrl }}">
                                Return to password recovery
                            </a>
                        </div>

                        <div class="auth-page-footer">
                            <a href="{{ route('login') }}">
                                Back to sign in
                            </a>
                        </div>

                    </div>

                </div>
            </section>
        </main>
    </body>
</html>