<!DOCTYPE html>
<html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>@yield('title') · Lucan Assistant</title>
        <style>
            body { margin: 0; background: #f7f7f5; color: #1f2328; font: 16px/1.6 system-ui, -apple-system, "Segoe UI", sans-serif; }
            main { max-width: 42rem; margin: 0 auto; padding: 3rem 1rem; }
            h1 { font-size: 1.75rem; line-height: 1.3; margin: 0 0 .5rem; }
            h2 { font-size: 1.15rem; margin: 2rem 0 .5rem; }
            a { color: #0b5cad; }
            footer { margin-top: 3rem; padding-top: 1rem; border-top: 1px solid #d8d8d4; font-size: .9rem; color: #57606a; }
            @media (prefers-color-scheme: dark) {
                body { background: #16181b; color: #e6e6e3; }
                a { color: #6cb0f5; }
                footer { border-color: #33363b; color: #9aa0a6; }
            }
        </style>
    </head>
    <body>
        <main>
            @yield('content')
            <footer>
                SARL Lucan Horizon · <a href="{{ route('accueil') }}">Accueil</a> ·
                <a href="{{ route('confidentialite') }}">Règles de confidentialité</a> ·
                <a href="mailto:guillaume.lucan.immo@gmail.com">guillaume.lucan.immo@gmail.com</a>
            </footer>
        </main>
    </body>
</html>
