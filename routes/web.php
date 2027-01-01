<?php

use Illuminate\Support\Facades\Route;

// The site is for company staff only: the front page goes to the sign-in page.
Route::redirect('/', '/admin/login');
Route::redirect('/login', '/admin/login');
