<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f7f6f3">
    <title>Access denied | MediAssist</title>
    <style>
        :root {
            color-scheme: light;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto,
                "Helvetica Neue", Arial, sans-serif;
            color: #2f3437;
            background: #f7f6f3;
        }

        * {
            box-sizing: border-box;
        }

        body {
            min-width: 320px;
            min-height: 100vh;
            margin: 0;
            display: grid;
            grid-template-rows: auto 1fr;
            background: #f7f6f3;
        }

        .site-header {
            width: min(1120px, calc(100% - 48px));
            margin: 0 auto;
            padding: 22px 0;
            border-bottom: 1px solid #eae9e5;
        }

        .brand {
            color: #2f3437;
            font-size: 1.05rem;
            font-weight: 650;
            letter-spacing: -0.03em;
            text-decoration: none;
        }

        main {
            width: min(760px, calc(100% - 48px));
            margin: 0 auto;
            padding: clamp(64px, 13vh, 136px) 0 80px;
        }

        .eyebrow {
            width: fit-content;
            margin: 0 0 28px;
            padding: 7px 10px;
            border-radius: 4px;
            background: #fff0e6;
            color: #a54b18;
            font-size: 0.72rem;
            font-weight: 650;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .error-code {
            margin: 0 0 20px;
            color: #d4d8d7;
            font-size: clamp(6rem, 19vw, 11rem);
            font-weight: 600;
            line-height: 0.8;
        }

        h1 {
            max-width: 600px;
            margin: 0;
            color: #202426;
            font-size: clamp(2rem, 5vw, 3.25rem);
            font-weight: 500;
            line-height: 1.1;
        }

        .description {
            max-width: 470px;
            margin: 18px 0 30px;
            color: #787774;
            font-size: 1rem;
            line-height: 1.7;
        }

        .button {
            display: inline-block;
            padding: 11px 16px;
            border-radius: 5px;
            background: #176b87;
            color: #fff;
            font-weight: 600;
            text-decoration: none;
        }

        .brand:focus-visible,
        .button:focus-visible {
            outline: 3px solid #8abdd8;
            outline-offset: 3px;
        }

        @media (max-width: 520px) {
            .site-header,
            main {
                width: calc(100% - 36px);
            }

            .site-header {
                padding: 18px 0;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="<?= base_url('/') ?>">MediAssist</a>
    </header>

    <main>
        <p class="eyebrow">Access denied</p>
        <p class="error-code" aria-hidden="true">403</p>
        <h1>You don't have access to this page.</h1>
        <p class="description">
            Your account is signed in, but it doesn't have permission to view
            this page. Return to your dashboard to continue.
        </p>
        <a class="button" href="<?= base_url('/') ?>">Go to my dashboard</a>
    </main>
</body>
</html>
