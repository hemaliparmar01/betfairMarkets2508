<?php

namespace App\Http\Controllers\Admin\ContactMessages;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkDeleteRequest;
use App\Models\ContactMessage;
use App\Services\Admin\ContactMessageService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContactMessagesController extends Controller
{
    public function index(Request $request, ContactMessageService $contactMessageService): View
    {
        $contactMessages = $contactMessageService->getContactMessages($request->all());

        $spamCount = ContactMessage::query()->whereRaw('LOWER(TRIM(name)) = ?', ['robertbug'])->count();

        return view('admin.contact-messages.index', compact('contactMessages', 'spamCount'));
    }

    public function destroy(Request $request, ContactMessage $contactMessage): RedirectResponse
    {
        $request->validate(['confirm' => ['required', 'accepted']]);
        $contactMessage->delete();

        return to_route('admin.contact_messages.index')->with('success', __('Contact message deleted.'));
    }

    public function bulkDestroy(BulkDeleteRequest $request): RedirectResponse
    {
        $count = ContactMessage::query()->whereIn('id', $request->validated('ids'))->delete();

        return to_route('admin.contact_messages.index')->with('success', __(':count contact messages deleted.', ['count' => $count]));
    }

    public function destroySpam(Request $request): RedirectResponse
    {
        $data = $request->validate(['confirm' => ['required', 'accepted'], 'expected_count' => ['required', 'integer', 'min:1']]);
        $count = DB::transaction(function () use ($data): int {
            $ids = ContactMessage::query()->whereRaw('LOWER(TRIM(name)) = ?', ['robertbug'])->lockForUpdate()->pluck('id');
            if ($ids->count() !== (int) $data['expected_count']) {
                throw ValidationException::withMessages(['confirm' => __('The spam count changed. Refresh and confirm again.')]);
            }

            return ContactMessage::query()->whereIn('id', $ids)->delete();
        });

        return to_route('admin.contact_messages.index')->with('success', __(':count contact messages deleted.', ['count' => $count]));
    }
}
