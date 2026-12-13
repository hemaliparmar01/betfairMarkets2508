<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MatchScenarioSetting;
use App\Services\MatchScenarioRules;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class MatchScenarioSettingsController extends Controller
{
    public function edit(): View
    {
        return view('admin.scenario-settings', ['settings' => MatchScenarioSetting::current()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['system_prompt' => ['required', 'string', 'min:50', 'max:20000'], 'rules' => ['required', 'json', 'max:30000']]);
        $rules = json_decode($data['rules'], true);
        try {
            if (! is_array($rules)) {
                throw new InvalidArgumentException('Rules must be a JSON object.');
            }
            MatchScenarioRules::validateRules($rules);
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['rules' => $error->getMessage()]);
        }
        MatchScenarioSetting::current()->update(['system_prompt' => $data['system_prompt'], 'rules' => $rules]);

        return back()->with('success', 'Scenario settings saved. Existing analyses keep their original rule and prompt versions.');
    }
}
