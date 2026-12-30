<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| This project is a JSON REST API. The root route only returns a small
| discovery document so that visiting the backend in a browser is not a
| dead end.
|
*/

Route::get('/', function () {
    return response()->json([
        'name' => config('app.name'),
        'api' => 'REST API',
        'version' => 'v1',
        'base_url' => url('/api/v1'),
        'health' => url('/api/v1/auth/me'),
        'docs' => 'See docs/api-contract.md in the backend repository.',
    ]);
});
