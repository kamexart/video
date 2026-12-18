<?php

namespace App\Http\Controllers;

use App\Models\Tour;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TourController extends Controller
{
    public function index(Request $request, ?Tour $tour = null): View|RedirectResponse
    {
        if ($request->user()->is_admin) {
            return redirect('/admin/videos');
        }
        abort_if($tour && ! $tour->assignedTo($request->user()->id), 403);
        $tours = $request->user()->tours()->with('subject')->withCount(['videos' => fn ($q) => $q->where('user_id', $request->user()->id)->whereNotNull('uploaded_at')])->latest('held_on')->orderBy('round')->latest('tours.id')->get();
        $tour ??= $tours->first(fn (Tour $candidate): bool => $candidate->held_on->isToday()) ?? $tours->first();
        $videos = $tour?->videos()->where('user_id', $request->user()->id)->latest('id')->get() ?? collect();

        return view('tours', compact('tours', 'tour', 'videos'));
    }
}
