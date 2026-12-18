<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContactInquiryController
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'purpose' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'regex:/^[+]?[0-9]{7,15}$/'],
            'query' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        DB::table('contact_inquiries')->insert($data);

        return response()->json(['message' => 'Thank you. We received your message.'], 201);
    }

    private function pending(Request $request)
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->canManageRoles()
            || in_array('customers.view', $user->permissionKeys(), true)), 403);

        return DB::table('contact_inquiries')->whereNull('handled_at');
    }

    public function index(Request $request)
    {
        return response()->json($this->pending($request)->orderBy('id')->limit(20)->get())
            ->header('Cache-Control', 'private, no-store');
    }

    public function handle(Request $request, int $id)
    {
        $this->pending($request)->where('id', $id)->update(['handled_at' => now()]);

        return response()->json(['message' => 'Inquiry handled.']);
    }
}
