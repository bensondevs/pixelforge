<?php

namespace App\Http\Controllers\Credits;

use App\Http\Controllers\Controller;
use App\Http\Requests\Credits\PurchaseCreditsRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\DataTransferObjects\CreditLedgerEntry;
use PromptEdit\Finance\Support\Money\CreditFormatter;

/**
 * The credits page and the till.
 *
 * The two halves of the read agree by construction. `balance.balanceCents` is the wallet total, and a
 * hold is already a withdrawal inside it, so `balance.reservedCents` and the hold's own ledger row
 * describe the same cents from two directions - what is spendable, and where the rest went - without
 * either number being subtracted twice. Rows come from `UserCreditLedger`, which shows confirmed
 * transactions only: a movement still in flight has not happened yet, and listing it would show
 * credits the user cannot spend.
 *
 * Buying, on the other hand, is deliberately fake. There is no payment provider in this build, so
 * `store()` mints the credits directly and the idempotency key is what keeps a double-clicked button
 * from doubling the balance: `TopUpCredits` writes the row at most once per key, and every request
 * gets its own uuid.
 */
class CreditController extends Controller
{
    /** The rows one page can show, and the most the ledger is ever read at once. */
    private const int LEDGER_ROWS = 50;

    public function __construct(private readonly TopUpCredits $topUpCredits) {}

    /**
     * This user's balance and the history behind it, newest first.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('credits/Index', [
            'balance' => $user->getCreditBalance()->toSharedArray(),
            'entries' => array_map(
                static fn (CreditLedgerEntry $entry): array => $entry->toArray(),
                $user->getCreditLedger()->entries(self::LEDGER_ROWS),
            ),
            // The dialog's buttons, from the same list `PurchaseCreditsRequest` describes. Sending the
            // numbers rather than letting the frontend keep its own copy is what keeps a changed
            // preset from becoming a button the server then refuses.
            'purchasePresets' => array_values(array_map(
                static fn (mixed $cents): int => (int) $cents,
                (array) config('finance.purchase_presets', []),
            )),
        ]);
    }

    /**
     * Add credits to the signed-in user's balance.
     */
    public function store(PurchaseCreditsRequest $request): RedirectResponse
    {
        ($this->topUpCredits)(
            user: $request->user(),
            amountCents: $request->amountCents(),
            idempotencyKey: 'purchase:' . Str::uuid(),
            description: __('Purchased :amount of credits', [
                'amount' => CreditFormatter::usd($request->amountCents()),
            ]),
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Credits added.'),
        ]);

        return to_route('credits.index');
    }
}
