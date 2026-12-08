<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class SpaController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('app', ['basePath' => rtrim($request->getBasePath(), '/')]);
    }
}
