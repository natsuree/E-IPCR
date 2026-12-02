<?php

namespace App\Services;

use App\Models\Ipcr;
use App\Models\IpcrItem;
use App\Models\IpcrReview;
use Illuminate\Support\Str;

/**
 * What changed on an IPCR, from the snapshots saved with each submission and decision.
 *
 *  - byEmployee(): what the employee changed between the previous submission and the
 *    latest one (accomplishments, self-ratings, added/removed targets, MOV link).
 *    Shown to the Department Head, Dean and other reviewers after a resubmission.
 *  - byReviewers(): ratings and remarks the reviewers changed since the latest submission.
 *    Shown to the employee when the IPCR is returned, and to the reviewers in the cycle.
 *
 * Each row: ['target' => label, 'what' => field, 'before' => ?, 'after' => ?, 'by' => ?].
 * Snapshots saved before a field was recorded are skipped for that field rather than guessed.
 */
class IpcrChanges
{
    public function byEmployee(Ipcr $ipcr): array
    {
        $submissions = $this->submissions($ipcr);
        if ($submissions->count() < 2) {
            return [];
        }
        [$previous, $latest] = [$submissions[$submissions->count() - 2], $submissions->last()];
        if (! is_array($previous->item_ratings) || ! is_array($latest->item_ratings)) {
            return [];
        }

        $rows = $this->compare($previous->item_ratings, $latest->item_ratings, ['actual_accomplishment' => 'Accomplishment', 'rating' => 'Self-rating', 'target' => 'Target'], true);

        if ($previous->mov_url !== null && $latest->mov_url !== null && $previous->mov_url !== $latest->mov_url) {
            $rows[] = ['target' => 'Whole IPCR', 'what' => 'MOV link', 'before' => $previous->mov_url ?: 'none', 'after' => $latest->mov_url ?: 'none', 'by' => 'Employee'];
        }

        return $rows;
    }

    public function byReviewers(Ipcr $ipcr): array
    {
        $latest = $this->submissions($ipcr)->last();
        if (! $latest || ! is_array($latest->item_ratings)) {
            return [];
        }

        // While returned, compare with the return decision (the employee may already be editing);
        // while in review, compare with the targets as they are now.
        $return = $ipcr->status->value === 'returned'
            ? $ipcr->reviews->where('id', '>', $latest->id)->where('action', 'returned')->last()
            : null;
        $now = $return?->item_ratings ?? app(IpcrWorkflow::class)->itemSnapshot($ipcr);

        return $this->compare($latest->item_ratings, $now, ['rating' => 'Rating', 'remarks' => 'Remarks'], false);
    }

    /** @return \Illuminate\Support\Collection<int, IpcrReview> */
    private function submissions(Ipcr $ipcr)
    {
        return $ipcr->reviews->whereIn('action', ['submitted', 'resubmitted'])->sortBy('id')->values();
    }

    private function compare(array $before, array $after, array $fields, bool $targetsAddedOrRemoved): array
    {
        $old = collect($before)->keyBy('item_id');
        $new = collect($after)->keyBy('item_id');
        $rows = [];

        foreach ($new as $id => $row) {
            $label = $this->label($row);
            if (! $old->has($id)) {
                if ($targetsAddedOrRemoved) {
                    $rows[] = ['target' => $label, 'what' => 'Target added', 'before' => null, 'after' => $row['target'] ?? $row['indicator'], 'by' => 'Employee'];
                }
                continue;
            }
            $was = $old[$id];
            foreach ($fields as $field => $name) {
                if (! array_key_exists($field, $was) || ! array_key_exists($field, $row)) {
                    continue; // not recorded in an older snapshot
                }
                if ((string) ($was[$field] ?? '') !== (string) ($row[$field] ?? '')) {
                    $rows[] = [
                        'target' => $label,
                        'what' => $name,
                        'before' => $was[$field],
                        'after' => $row[$field],
                        'by' => $field === 'rating' ? (IpcrItem::RATING_SOURCES[$row['rated_by'] ?? ''] ?? null) : null,
                    ];
                }
            }
        }

        if ($targetsAddedOrRemoved) {
            foreach ($old->diffKeys($new) as $row) {
                $rows[] = ['target' => $this->label($row), 'what' => 'Target removed', 'before' => $row['target'] ?? $row['indicator'], 'after' => null, 'by' => 'Employee'];
            }
        }

        return $rows;
    }

    private function label(array $row): string
    {
        return (Ipcr::SECTIONS[$row['section']] ?? $row['section']).' #'.$row['number'].' · '.Str::limit($row['indicator'], 70);
    }
}
