<?php

use App\Http\Controllers\EndpointExportController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');
    Route::livewire('endpoints', 'pages::endpoints.index')->name('endpoints.index');
    Route::livewire('endpoints/create', 'pages::endpoints.create')->name('endpoints.create');
    Route::get('endpoints/export', EndpointExportController::class)->name('endpoints.export');
    Route::livewire('endpoints/{endpoint}', 'pages::endpoints.show')->name('endpoints.show');
    Route::livewire('endpoints/{endpoint}/edit', 'pages::endpoints.edit')->name('endpoints.edit');
    Route::livewire('alerts', 'pages::alerts.index')->name('alerts.index');
    Route::livewire('operations', 'pages::operations.index')->name('operations.index');
});

require __DIR__.'/settings.php';
