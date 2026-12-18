<?php

namespace App\Http\Controllers;

use App\Services\UserImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ImportController extends Controller
{
    public function show(Request $request): View
    {
        abort_unless($request->user()->is_admin, 403);

        return view('import');
    }

    public function store(Request $request, UserImport $service): RedirectResponse
    {
        abort_unless($request->user()->is_admin, 403);
        $request->validate(['file' => 'required|file|max:2048|extensions:xlsx,csv'], ['file.*' => 'Выберите CSV или XLSX до 2 МБ.']);
        set_time_limit(600);
        $count = $service->import($request->file('file'));

        return to_route('import')->with('status', "Создано площадок — $count.");
    }
}
