<?php

namespace App\Http\Controllers;

use App\Generations\Dispatcher;
use App\Generations\Generation;
use App\Generations\SubmissionRules;
use App\Generations\TransitionService;
use App\Http\Requests\StoreGenerationRequest;
use App\Models\User;
use App\Money\Estimator;
use App\Pricing\PricingSnapshot;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GenerationController extends Controller
{
    public function __construct(
        private readonly SubmissionRules $rules,
        private readonly TransitionService $transitions,
        private readonly Estimator $estimator,
        private readonly Dispatcher $dispatcher,
    ) {}

    public function store(StoreGenerationRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $label = (string) config('pixelforge.active_label');
        $input = $request->validated();

        try {
            $created = DB::transaction(fn (): bool => $this->accept($user, $label, $input));
        } catch (UniqueConstraintViolationException $e) {
            $exists = Generation::query()
                ->where('user_id', $user->id)
                ->where('client_submission_id', $input['client_submission_id'])
                ->exists();
            if (! $exists) {
                throw $e;
            }
            $created = false;
        }

        if ($created) {
            $this->dispatcher->run($label);
        }

        return back();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function accept(User $user, string $label, array $input): bool
    {
        DB::select('select pg_advisory_xact_lock(?::int, ?::int)', [SubmissionRules::USER_LOCK, $user->id]);

        $submissionId = (string) $input['client_submission_id'];
        if (Generation::query()->where('user_id', $user->id)->where('client_submission_id', $submissionId)->exists()) {
            return false;
        }

        $refusal = $this->rules->check($user, $label);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['submission' => $refusal]);
        }

        $references = array_values($input['reference_images'] ?? []);
        $estimate = $this->estimator->estimate(
            (string) $input['prompt'],
            (string) $input['size'],
            (string) $input['quality'],
            count($references),
            PricingSnapshot::query()->orderByDesc('fetched_at')->orderByDesc('id')->firstOrFail()->body,
            BigDecimal::of((string) config('pixelforge.markup')),
        );

        $this->transitions->submit([
            'user_id' => $user->id,
            'client_submission_id' => $submissionId,
            'api_key_label' => $label,
            'prompt' => $input['prompt'],
            'size' => $input['size'],
            'quality' => $input['quality'],
            'reference_images' => $references,
            'markup' => BigDecimal::of((string) config('pixelforge.markup')),
            'estimate_min_usd' => $estimate->min,
            'estimate_max_usd' => $estimate->max,
        ]);
        $this->rules->recordAccepted($user);

        return true;
    }
}
