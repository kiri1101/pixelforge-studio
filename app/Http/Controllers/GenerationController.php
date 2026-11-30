<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreGenerationRequest;
use Illuminate\Http\RedirectResponse;

class GenerationController extends Controller
{
    public function store(StoreGenerationRequest $request): RedirectResponse
    {
        return back();
    }
}
