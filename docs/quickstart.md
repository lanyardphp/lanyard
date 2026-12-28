# Quickstart

One sign-in on your own machine, from nothing: a fresh Laravel app on Breeze becomes the identity provider, and a second fresh Laravel app signs in to it with `lanyard/connect`. You need PHP 8.5 or later, Composer, Node and npm. Both apps run on SQLite with `php artisan serve`, the provider at `localhost:8100` and the app at `127.0.0.1:8101`: two hosts, since a browser shares cookies between the ports of one host.

1. The identity provider, with Breeze's sign-in pages (its install runs `npm install` and `npm run build`):

    ```bash
    composer create-project laravel/laravel idp && cd idp
    composer require laravel/breeze --dev
    php artisan breeze:install blade --no-interaction
    ```

2. Lanyard in it, from [`lanyard/laravel`'s install](../packages/laravel/README.md#install), with the issuer it's served at here and a person to sign in as (`php artisan db:seed` adds `test@example.com`, with the password `password`):

    ```bash
    composer require lanyard/lanyard lanyard/laravel
    echo "LANYARD_SECRETS=1:$(openssl rand -base64 32)" >> .env   # Lanyard's own secret, never APP_KEY
    echo "LANYARD_ISSUER=http://localhost:8100" >> .env
    php artisan migrate
    php artisan lanyard:keys:rotate
    php artisan db:seed
    ```

3. The app, with [`lanyard/connect`'s install](../packages/connect/README.md#install). Connect gives each person who signs in a user of their own that holds nothing but their subject ([shadow users](../packages/connect/README.md#shadow-users)), so the users table's name, email and password have to take null (the `perl` line adds `->nullable()` to those three in the users migration):

    ```bash
    cd .. && composer create-project laravel/laravel app && cd app
    composer require lanyard/connect
    perl -pi -e 's/string\(\x27(name|email|password)\x27\)(?!->primary)/$&->nullable()/' database/migrations/0001_01_01_000000_create_users_table.php
    php artisan migrate:fresh
    ```

4. Register the app at the provider, open to everyone with an account there, give the app its client ID and secret, and add a page that shows who is signed in:

    ```bash
    (cd ../idp && php artisan lanyard:client "Quickstart app" --access=everyone \
        --redirect-uri=http://127.0.0.1:8101/auth/callback \
        --post-logout-redirect-uri=http://127.0.0.1:8101 \
        --backchannel-logout-uri=http://127.0.0.1:8101/api/oidc/backchannel-logout) | grep '^OIDC_CLIENT_' >> .env
    printf 'OIDC_ISSUER=http://localhost:8100\nOIDC_PROFILE=lanyard\n' >> .env
    echo "Route::get('/me', fn () => session('oidc.claims'))->middleware('auth');" >> routes/web.php
    ```

5. Serve both, each in a terminal of its own:

    ```bash
    php artisan serve --port=8101               # here, in app
    cd idp && php artisan serve --port=8100     # in the folder that holds both apps
    ```

6. Open http://127.0.0.1:8101/me: it sends you to the provider's sign-in page, and once you sign in there as `test@example.com` with `password`, it shows the claims the app keeps for you, your `sub`, name and email among them.

This is a trial on your own machine. For a real install, [the install docs](install.md#embed-lanyard-into-an-existing-app) say what it leaves out (a queue worker, without which back-channel logout waits, and the scheduler) and the risk of embedding the provider in an app; the production settings, https among them, are in [`lanyard/lanyard`'s README](../packages/lanyard/README.md) and [`lanyard/connect`'s](../packages/connect/README.md). The other way in is a standalone provider: the server, [lanyardphp/server](https://github.com/lanyardphp/server).
