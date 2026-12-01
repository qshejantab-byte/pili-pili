<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('pos.payments.return_title') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f5f3ef; color: #1c1917; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }
        main { max-width: 26rem; margin: 1.5rem; padding: 2rem; background: #fff; border: 1px solid #e7e5e4; border-radius: 14px; text-align: center; }
        .mark { width: 3rem; height: 3rem; margin: 0 auto 1rem; border-radius: 12px; background: #c8461d; color: #fff; display: grid; place-items: center; font-weight: 700; font-size: 1.25rem; }
        h1 { font-size: 1.25rem; margin: 0 0 .5rem; }
        p { margin: .5rem 0 0; color: #57534e; line-height: 1.5; }
    </style>
</head>
<body>
<main>
    <div class="mark" aria-hidden="true">P</div>
    <h1>{{ __('pos.payments.return_title') }}</h1>
    <p>{{ __('pos.payments.return_body') }}</p>
    <p lang="fr">{{ trans('pos.payments.return_body', [], 'fr') }}</p>
</main>
</body>
</html>
