<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f7f6f3">
    <title>Page not found | MediAssist</title>

    <style>
        :root {
            color-scheme: light;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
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
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid #eae9e5;
        }

        .brand {
            color: #2f3437;
            font-size: 1.05rem;
            font-weight: 650;
            letter-spacing: -0.03em;
            text-decoration: none;
        }

        .header-label {
            color: #787774;
            font-size: 0.75rem;
            letter-spacing: 0.08em;
            text-transform: uppercase;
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
            background: #e1f3fe;
            color: #1f6c9f;
            font-size: 0.72rem;
            font-weight: 650;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .error-code {
            margin: 0 0 20px;
            color: #d4d8d7;
            font-family: Georgia, "Times New Roman", serif;
            font-size: clamp(6rem, 19vw, 11rem);
            font-weight: 400;
            letter-spacing: -0.08em;
            line-height: 0.8;
        }

        h1 {
            max-width: 600px;
            margin: 0;
            color: #202426;
            font-family: Georgia, "Times New Roman", serif;
            font-size: clamp(2rem, 5vw, 3.25rem);
            font-weight: 400;
            letter-spacing: -0.04em;
            line-height: 1.1;
        }

        .description {
            max-width: 470px;
            margin: 18px 0 30px;
            color: #787774;
            font-size: 1rem;
            line-height: 1.7;
        }

        .home-link {
            min-height: 44px;
            display: inline-flex;
            align-items: center;
            padding: 0 17px;
            border: 1px solid #202426;
            border-radius: 5px;
            background: #202426;
            color: #fff;
            font-size: 0.9rem;
            font-weight: 550;
            text-decoration: none;
            transition: background-color 160ms ease, transform 160ms ease;
        }

        .home-link:hover {
            background: #383e40;
            color: #fff;
        }

        .home-link:active {
            transform: scale(0.98);
        }

        .home-link:focus-visible,
        .brand:focus-visible {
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

            .header-label {
                font-size: 0.65rem;
            }
        }

        @media (max-height: 600px) {
            .site-header {
                padding: 12px 0;
            }

            main {
                padding: 24px 0;
            }

            .eyebrow {
                margin-bottom: 14px;
            }

            .error-code {
                margin-bottom: 12px;
                font-size: clamp(4rem, 13vw, 7rem);
            }

            h1 {
                font-size: clamp(1.75rem, 3.5vw, 2.25rem);
            }

            .description {
                margin: 10px 0 16px;
                line-height: 1.45;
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
        <span class="header-label">Page status</span>
    </header>

    <main>
        <p class="eyebrow">Page not found</p>
        <p class="error-code" aria-hidden="true">404</p>
        <h1>We couldn't find that page.</h1>
        <p class="description">
            The address may be incorrect, or the page may have moved.
        </p>
        <a class="home-link" href="<?= base_url('/') ?>">Return to MediAssist</a>
    </main>
</body>
</html>
