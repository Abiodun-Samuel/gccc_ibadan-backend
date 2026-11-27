<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexHangoutRegistrationsRequest;
use App\Http\Resources\HangoutRegistrationResource;
use App\Models\HangoutRegistration;
use App\Models\HangoutRegistrationChild;
use App\Services\HangoutRegistrationService;
use App\Services\HangoutTickListService;
use App\Services\MatService;
use App\Services\PaintballGroupService;
use App\Support\SimpleXlsx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Admin side of the GCCC Hangout: who registered, the downloads, and
 * deleting a registration or one child on it.
 */
class HangoutRegistrationController extends Controller
{
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(
        private readonly HangoutRegistrationService $service,
        private readonly PaintballGroupService $paintball,
        private readonly MatService $mats,
        private readonly HangoutTickListService $lists,
    ) {}

    /**
     * GET /api/admin/hangout/registrations
     *
     * Filters: search, game, menu (a meal, or 'none'), support (with|without).
     * Sort: sort + direction.
     */
    public function index(IndexHangoutRegistrationsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $page = $this->service->query($filters)
            ->paginate($filters['per_page'] ?? 20)
            ->withQueryString();

        return $this->successResponse([
            'registrations' => HangoutRegistrationResource::collection($page->getCollection()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
                'last_page'    => $page->lastPage(),
                'from'         => $page->firstItem(),
                'to'           => $page->lastItem(),
                'links'        => $page->linkCollection()->toArray(),
            ],
            'summary' => $this->service->summary() + [
                'paintball' => [
                    'min_group_size' => $this->paintball->minGroupSize(),
                    'groups'         => $this->paintball->forAdmin(),
                ],
            ],
        ], 'Hangout registrations retrieved successfully.');
    }

    /**
     * DELETE /api/admin/hangout/registrations/{id}
     *
     * Deletes a registration and the children on it (they're registered
     * under the adult). Their places on the mats and in the paintball groups
     * are freed and no one else moves; a mat left empty goes the next time
     * the mats are read. It can't be undone.
     */
    public function destroy(int $id): JsonResponse
    {
        $registration = HangoutRegistration::find($id);
        if (!$registration) {
            return $this->errorResponse('That registration has already been deleted. Refresh to see the latest registrations.', Response::HTTP_NOT_FOUND);
        }

        $children = $registration->children()->count();
        $registration->delete(); // The children go with it (cascade).
        $with = match ($children) {
            0       => '',
            1       => ' and their child',
            default => " and their {$children} children",
        };

        return $this->successResponse(null, "Deleted {$registration->full_name}’s registration{$with}.");
    }

    /**
     * DELETE /api/admin/hangout/registrations/{registration}/children/{child}
     *
     * Deletes one child from a registration. The adult and their other
     * children stay, and the registration's "last updated" stays the
     * member's own. A child's row is made again each time the parent updates,
     * so an id from before an update is gone: 404, to refresh.
     */
    public function destroyChild(int $registration, int $child): JsonResponse
    {
        $found = HangoutRegistrationChild::query()
            ->with('registration:id,full_name')
            ->where('hangout_registration_id', $registration)
            ->find($child);
        if (!$found) {
            return $this->errorResponse('That child isn’t on this registration any more. Refresh to see the latest registrations.', Response::HTTP_NOT_FOUND);
        }

        $found->delete();

        return $this->successResponse(null, "Deleted {$found->full_name} from {$found->registration->full_name}’s registration.");
    }

    /** The mats sheet: a bold line per mat, then the people on it. */
    private function matRows(): array
    {
        $plural = fn(int $n, string $one, string $many) => "{$n} " . ($n === 1 ? $one : $many);
        $rows = [];
        foreach ($this->mats->forAdmin()['mats'] as $mat) {
            $mix = [
                $plural($mat['glory_team'], 'Glory Team', 'Glory Team'),
                $plural($mat['women'], 'woman', 'women'),
                $plural($mat['men'], 'man', 'men'),
            ];
            if ($mat['children']) {
                $mix[] = $plural($mat['children'], 'child', 'children');
            }
            $rows[] = ['values' => ["Mat {$mat['number']}", $plural($mat['size'], 'person', 'people') . ': ' . implode(', ', $mix)], 'bold' => true];
            foreach ($mat['members'] as $member) {
                $rows[] = [
                    null, $member['full_name'], $member['gender'] ?? 'Not given', $member['child'] ? 'Child' : 'Adult',
                    $member['glory_team'] ? 'Yes' : null, $member['parent'], $member['phone_number'], $member['present'] ? 'Yes' : null,
                ];
            }
        }

        return $rows;
    }

    /**
     * The columns for each registration (one row per adult), shared by the
     * Excel sheet and the CSV so the two always match: lower-case headers,
     * with name, email and mat first, then every other detail, ending with
     * attendance on the day and feedback. Each is [header, type, width,
     * value]. `$mats` is MatService::labels()['adult'].
     */
    private function registrationColumns(array $mats): array
    {
        return [
            ['name', 'text', 28, fn(HangoutRegistration $r) => $r->full_name],
            ['email', 'text', 32, fn(HangoutRegistration $r) => $r->email],
            ['mat', 'text', 9, fn(HangoutRegistration $r) => $mats[$r->id] ?? null],
            ['gender', 'text', 11, fn(HangoutRegistration $r) => $r->gender ?? 'Not given'],
            ['phone_number', 'text', 17, fn(HangoutRegistration $r) => $r->phone_number],
            ['whatsapp_number', 'text', 17, fn(HangoutRegistration $r) => $r->whatsapp_number],
            ['game', 'text', 28, fn(HangoutRegistration $r) => $r->game],
            ['game_price', 'money', 13, fn(HangoutRegistration $r) => $this->service->gamePrice($r->game, 'adult')],
            ['meal', 'text', 18, fn(HangoutRegistration $r) => $r->menu ?? 'Not chosen yet'],
            ['children', 'integer', 10, fn(HangoutRegistration $r) => $r->children->count()],
            ['support_pledged', 'money', 16, fn(HangoutRegistration $r) => $r->support_amount !== null ? (float) $r->support_amount : null],
            ['registered', 'date', 18, fn(HangoutRegistration $r) => $r->created_at],
            ['last_updated', 'date', 18, fn(HangoutRegistration $r) => $r->updated_at],
            ['attended', 'text', 10, fn(HangoutRegistration $r) => $r->attended_at ? 'Yes' : 'No'],
            ['attended_at', 'date', 18, fn(HangoutRegistration $r) => $r->attended_at],
            ['children_attended', 'integer', 18, fn(HangoutRegistration $r) => $r->children->whereNotNull('attended_at')->count()],
            ['feedback', 'text', 60, fn(HangoutRegistration $r) => $r->feedback],
            ['played', 'text', 9, fn(HangoutRegistration $r) => $r->played_at ? 'Yes' : 'No'],
            ['children_played', 'integer', 16, fn(HangoutRegistration $r) => $r->children->whereNotNull('played_at')->count()],
            ['served', 'text', 9, fn(HangoutRegistration $r) => $r->served_at ? 'Yes' : 'No'],
            ['children_served', 'integer', 16, fn(HangoutRegistration $r) => $r->children->whereNotNull('served_at')->count()],
            ['support_received', 'text', 17, fn(HangoutRegistration $r) => $r->support_amount === null ? null : ($r->support_received_at ? 'Yes' : 'No')],
        ];
    }

    /** Spreadsheet column definitions from [header, type, width, value] columns. */
    private static function sheetColumns(array $columns): array
    {
        return array_map(fn(array $column) => ['title' => $column[0], 'type' => $column[1], 'width' => $column[2]], $columns);
    }

    /**
     * GET /api/admin/hangout/registrations/export/csv
     *
     * The registrations matching the same filters as a CSV, for a mail merge
     * or a spreadsheet: one row per adult (children have no email of their
     * own; the `children` column counts them), with the same columns as the
     * Excel sheet, headers in lower case, starting `name`, `email`, `mat`.
     * Anyone waiting is seated first. No byte-order mark, so mail-merge tools
     * read the first header as `name`.
     */
    public function exportCsv(IndexHangoutRegistrationsRequest $request): Response
    {
        $columns = $this->registrationColumns($this->mats->labels()['adult']);
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_column($columns, 0), ',', '"', '');
        foreach ($this->service->query($request->validated())->lazy(500) as $registration) {
            fputcsv($out, array_map(fn(array $column) => self::csvValue($column[1], $column[3]($registration)), $columns), ',', '"', '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        $filename = 'gccc-hangout-2026-registrations-' . now()->format('Y-m-d') . '.csv';

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * A value as CSV text: times as "2026-11-28 10:00" (Lagos time), amounts
     * as plain numbers (5000, 2500.5), nothing for an empty value, and text
     * guarded against running as a formula (see csvCell()).
     */
    private static function csvValue(string $type, mixed $value): string
    {
        return match (true) {
            $value === null      => '',
            $type === 'date'     => $value->format('Y-m-d H:i'),
            $type === 'money'    => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'),
            $type === 'integer'  => (string) $value,
            default              => self::csvCell((string) $value),
        };
    }

    /**
     * A CSV cell that can't run as a formula when the file is opened in a
     * spreadsheet: one starting with =, +, -, @, a tab or a return gets a
     * leading apostrophe. Real names and emails don't start with these. A
     * phone number (digits, spaces, +, -, brackets) can't run anything, so
     * "+234 801 …" is left as it is.
     */
    private static function csvCell(string $value): string
    {
        if ($value === '' || preg_match('/^[0-9+\-\s()]+$/', $value)) {
            return $value;
        }

        return str_contains("=+-@\t\r", $value[0]) ? "'{$value}" : $value;
    }

    /** The paintball groups sheet: a bold line per group, then its members. */
    private function paintballRows(): array
    {
        $rows = [];
        foreach ($this->paintball->forAdmin() as $group) {
            $rows[] = ['values' => [
                "{$group['number']}. {$group['name']}",
                "{$group['size']} players: {$group['women']} women, {$group['men']} men" . ($group['children'] ? ", {$group['children']} children" : ''),
                null, null, trim("{$group['reference']} · {$group['motto']}", ' ·'),
            ], 'bold' => true];
            foreach ($group['members'] as $member) {
                $rows[] = [
                    null, $member['full_name'], $member['gender'] ?? 'Not given', $member['child'] ? 'Child' : 'Adult',
                    $member['parent'], $member['phone_number'],
                ];
            }
        }

        return $rows;
    }

    /**
     * GET /api/admin/hangout/registrations/export
     *
     * An Excel workbook for the registrations matching the same filters: the
     * adults with their full details and mat (the same columns as the CSV),
     * the children they're bringing (with their mat and their parent's
     * contact), the paintball groups and the mats, then a summary sheet (all
     * registrations) with the cost estimate at adult and children's prices,
     * people and meals (and, on the day, the cost so far, meals served and
     * pledges received), then printable lists of each game's players and
     * each meal's people with a column to tick by hand. Headers are in lower
     * case.
     */
    public function export(IndexHangoutRegistrationsRequest $request): Response
    {
        $filters = $request->validated();
        $registrations = fn() => $this->service->query($filters)->lazy(500);
        $mats = $this->mats->labels();
        $columns = $this->registrationColumns($mats['adult']);

        $adults = function () use ($registrations, $columns) {
            $number = 0;
            foreach ($registrations() as $registration) {
                yield [++$number, ...array_map(fn(array $column) => $column[3]($registration), $columns)];
            }
        };

        $children = function () use ($registrations, $mats) {
            $number = 0;
            foreach ($registrations() as $registration) {
                foreach ($registration->children as $child) {
                    yield [
                        ++$number,
                        $child->full_name,
                        $child->gender,
                        $child->game,
                        $this->service->gamePrice($child->game, 'child'),
                        $child->menu,
                        $mats['child'][$child->id] ?? null,
                        $registration->full_name,
                        $registration->phone_number,
                        $registration->email,
                        $child->attended_at ? 'Yes' : 'No',
                        $child->attended_at,
                        $child->played_at ? 'Yes' : 'No',
                        $child->served_at ? 'Yes' : 'No',
                    ];
                }
            }
        };

        $xlsx = (new SimpleXlsx())
            ->addSheet('Registrations', self::sheetColumns([['#', 'integer', 6], ...$columns]), $adults())
            ->addSheet('Children', [
                ['title' => '#', 'type' => 'integer', 'width' => 6],
                ['title' => 'name', 'type' => 'text', 'width' => 28],
                ['title' => 'gender', 'type' => 'text', 'width' => 11],
                ['title' => 'game', 'type' => 'text', 'width' => 28],
                ['title' => 'game_price', 'type' => 'money', 'width' => 13],
                ['title' => 'meal', 'type' => 'text', 'width' => 18],
                ['title' => 'mat', 'type' => 'text', 'width' => 9],
                ['title' => 'parent_name', 'type' => 'text', 'width' => 28],
                ['title' => 'parent_phone_number', 'type' => 'text', 'width' => 20],
                ['title' => 'parent_email', 'type' => 'text', 'width' => 32],
                ['title' => 'attended', 'type' => 'text', 'width' => 10],
                ['title' => 'attended_at', 'type' => 'date', 'width' => 18],
                ['title' => 'played', 'type' => 'text', 'width' => 9],
                ['title' => 'served', 'type' => 'text', 'width' => 9],
            ], $children())
            ->addSheet('Paintball groups', [
                ['title' => 'group', 'type' => 'text', 'width' => 30],
                ['title' => 'name', 'type' => 'text', 'width' => 28],
                ['title' => 'gender', 'type' => 'text', 'width' => 11],
                ['title' => 'adult_or_child', 'type' => 'text', 'width' => 15],
                ['title' => 'parent', 'type' => 'text', 'width' => 28],
                ['title' => 'phone_number', 'type' => 'text', 'width' => 17],
            ], $this->paintballRows())
            ->addSheet('Mats', [
                ['title' => 'mat', 'type' => 'text', 'width' => 46],
                ['title' => 'name', 'type' => 'text', 'width' => 28],
                ['title' => 'gender', 'type' => 'text', 'width' => 11],
                ['title' => 'adult_or_child', 'type' => 'text', 'width' => 15],
                ['title' => 'glory_team', 'type' => 'text', 'width' => 12],
                ['title' => 'parent', 'type' => 'text', 'width' => 28],
                ['title' => 'phone_number', 'type' => 'text', 'width' => 17],
                ['title' => 'present', 'type' => 'text', 'width' => 10],
            ], $this->matRows())
            ->addSheet('Summary', [
                ['title' => 'item', 'type' => 'text', 'width' => 30],
                ['title' => 'adults', 'type' => 'integer', 'width' => 9],
                ['title' => 'children', 'type' => 'integer', 'width' => 10],
                ['title' => 'adult_price', 'type' => 'money', 'width' => 15],
                ['title' => 'child_price', 'type' => 'money', 'width' => 15],
                ['title' => 'total', 'type' => 'money', 'width' => 17],
                ['title' => 'notes', 'type' => 'text', 'width' => 90],
            ], $this->summaryRows($this->service->summary()))
            // Printable lists to tick off on paper if the network fails: each game's players, each meal's people.
            ->addSheet('Games', self::tickColumns('game', 'played'), $this->tickRows('game', 'played_at', 'player', 'players', 'played'))
            ->addSheet('Meals', self::tickColumns('meal', 'served'), $this->tickRows('menu', 'served_at', 'person', 'people', 'served'))
            ->toString();

        $filename = 'gccc-hangout-2026-registrations-' . now()->format('Y-m-d') . '.xlsx';

        return response($xlsx, 200, [
            'Content-Type'        => self::XLSX,
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * The summary sheet, for every registration: the cost estimate (adults and
     * children each at their own price), people, meals, gender and support.
     * Columns: item, adults, children, adult price, child price, total, notes.
     */
    private function summaryRows(array $summary): array
    {
        $estimate = $summary['estimate'];
        $entry = $estimate['entry_fee'];
        $note = fn(array $price) => ($price['confirmed'] ? 'Confirmed. ' : 'Estimate only. ') . $price['source'];

        $rows = [['values' => ['Cost estimate at Agodi Gardens prices'], 'bold' => true]];
        foreach ($estimate['games'] as $game) {
            $notes = $game['subtotal'] === null ? 'No price yet: not in the totals.' : $note($game);
            if ($game['subtotal'] !== null && $game['unpriced']) {
                $notes = "{$game['unpriced']} without a price for their age, not counted. {$notes}";
            }
            $rows[] = [
                $game['game'], $game['adults'], $game['children'], $game['adult_price'], $game['child_price'], $game['subtotal'], $notes,
            ];
        }
        // The three totals, each on its own line.
        $rows[] = ['values' => [
            'Game fees total', null, null, null, null, $estimate['games_total'],
            $estimate['unpriced_players'] ? "{$estimate['unpriced_players']} people's games have no price yet and aren't counted." : null,
        ], 'bold' => true];
        $rows[] = ['values' => [
            'Gate fees total', $entry['adults'], $entry['children'], $entry['adult_price'], $entry['child_price'], $entry['total'],
            $entry['adult_price'] !== null || $entry['child_price'] !== null ? 'Everyone coming. ' . $note($entry) : 'No gate fee set.',
        ], 'bold' => true];
        $rows[] = ['values' => ['Estimated total', null, null, null, null, $estimate['total'], 'Game fees plus gate fees.'], 'bold' => true];

        $rows[] = [];
        $rows[] = ['values' => ['People', $summary['adults'], $summary['children'], null, null, null, "{$summary['people']} in all."], 'bold' => true];
        $attendance = $summary['attendance'];
        $rows[] = [
            'Marked present', $attendance['adults'], $attendance['children'], null, null, null,
            "{$attendance['people']} of {$summary['people']} people. Feedback from {$attendance['feedback']} " . ($attendance['feedback'] === 1 ? 'adult.' : 'adults.'),
        ];

        $rows[] = [];
        $rows[] = ['values' => ['Meals'], 'bold' => true];
        foreach ($summary['by_menu'] as $menu) {
            $rows[] = [$menu['name'], $menu['adults'], $menu['children'], null, null, null, "{$menu['count']} plates."];
        }
        $rows[] = ['Not chosen yet', $summary['without_menu'], null, null, null, null, 'Adults who registered before meals were added; they need to update their registration.'];

        $rows[] = [];
        $rows[] = ['values' => ['Gender'], 'bold' => true];
        foreach ($summary['by_gender'] as $gender) {
            $rows[] = [$gender['name'], $gender['adults'], $gender['children']];
        }
        $rows[] = ['Not given', $summary['without_gender'], null, null, null, null, 'Adults who registered before gender was asked; they need to update their registration.'];

        $rows[] = [];
        $rows[] = ['values' => ['Support pledged', null, null, null, null, $summary['total_pledged'], "{$summary['pledges']} pledges."], 'bold' => true];
        $received = $summary['support_received'];
        $rows[] = ['Support received', null, null, null, null, $received['amount'], "{$received['count']} of {$summary['pledges']} pledges have come in."];

        $rows[] = [];
        $rows[] = ['values' => ['Meals served'], 'bold' => true];
        foreach ($summary['meals_served'] as $menu => $count) {
            $rows[] = [(string) $menu, null, null, null, null, null, "{$count} served."];
        }

        $soFar = $summary['cost_so_far'];
        $rows[] = [];
        $rows[] = ['values' => ['Cost so far (who played, who came)'], 'bold' => true];
        foreach ($soFar['games'] as $game) {
            $rows[] = [$game['game'], $game['adults'], $game['children'], null, null, $game['subtotal'], 'Played.'];
        }
        $rows[] = ['values' => ['Game fees so far', null, null, null, null, $soFar['games_total']], 'bold' => true];
        $rows[] = ['values' => ['Gate fees so far', $soFar['gate']['adults'], $soFar['gate']['children'], null, null, $soFar['gate']['total'], 'Everyone marked present.'], 'bold' => true];
        $rows[] = ['values' => ['Total so far', null, null, null, null, $soFar['total'], 'Game fees plus gate fees, so far.'], 'bold' => true];

        return $rows;
    }

    /** A printable list's columns: the game (or meal), then each person, with a column to tick by hand. */
    private static function tickColumns(string $what, string $done): array
    {
        return [
            ['title' => $what, 'type' => 'text', 'width' => 34],
            ['title' => 'name', 'type' => 'text', 'width' => 28],
            ['title' => 'adult_or_child', 'type' => 'text', 'width' => 15],
            ['title' => 'parent', 'type' => 'text', 'width' => 28],
            ['title' => 'mat', 'type' => 'text', 'width' => 9],
            ['title' => 'phone_number', 'type' => 'text', 'width' => 17],
            ['title' => $done, 'type' => 'text', 'width' => 9],
            ['title' => 'tick', 'type' => 'text', 'width' => 8],
        ];
    }

    /**
     * A printable list: a bold line per game (or meal) with how many and how
     * many are ticked, then everyone on it by name, "Yes" for those already
     * ticked, and an empty column to tick by hand.
     */
    private function tickRows(string $field, string $mark, string $one, string $many, string $done): array
    {
        $rows = [];
        foreach ($this->lists->everyone($field) as $value => $list) {
            $rows[] = ['values' => [(string) $value, "{$list['total']} " . ($list['total'] === 1 ? $one : $many) . ", {$list['done']} {$done}"], 'bold' => true];
            foreach ($list['people'] as $person) {
                $rows[] = [
                    null, $person['full_name'], $person['child'] ? 'Child' : 'Adult', $person['parent'], $person['mat'], $person['phone_number'],
                    $person[$mark] ? 'Yes' : null, null,
                ];
            }
        }

        return $rows;
    }
}
