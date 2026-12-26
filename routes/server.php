<?php

use Illuminate\Support\Facades\Route;
use Worlds\WorldsController as Worlds;

Route::get('/', [Worlds::class, 'page']);
Route::get('/now', [Worlds::class, 'now']);
Route::get('/sizes', [Worlds::class, 'sizes']);
Route::post('/create', [Worlds::class, 'create']);
Route::post('/switch', [Worlds::class, 'switch']);
Route::post('/rename', [Worlds::class, 'rename']);
Route::post('/copy', [Worlds::class, 'copy']);
Route::post('/pack', [Worlds::class, 'pack']);
Route::get('/packs/{job}', [Worlds::class, 'packLink'])->whereNumber('job');
Route::post('/upload', [Worlds::class, 'upload']);
Route::post('/import', [Worlds::class, 'import']);
Route::post('/link', [Worlds::class, 'link']);
Route::post('/delete', [Worlds::class, 'delete']);
Route::post('/reset', [Worlds::class, 'reset']);
Route::post('/settings', [Worlds::class, 'settings']);
Route::get('/map', [Worlds::class, 'map']);
Route::get('/map/picture', [Worlds::class, 'picture']);
Route::post('/look', [Worlds::class, 'look']);
Route::post('/trim', [Worlds::class, 'trim']);
Route::post('/kept/{kept}', [Worlds::class, 'back'])->whereNumber('kept');
Route::delete('/kept/{kept}', [Worlds::class, 'forget'])->whereNumber('kept');
Route::post('/stuck/{job}', [Worlds::class, 'mend'])->whereNumber('job');
Route::delete('/stuck/{job}', [Worlds::class, 'drop'])->whereNumber('job');
Route::post('/cancel', [Worlds::class, 'cancel']);
