<?php

namespace App\Domain\Marketplace\Services;

use App\Domain\Marketplace\Models\Seller;
use App\Domain\Marketplace\Models\SellerKycDocument;
use App\Support\Hooks\HookManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SellerKycService
{
    public function submit(Seller $seller, string $documentType, UploadedFile $file, ?string $documentNumber = null): SellerKycDocument
    {
        if (! in_array($documentType, SellerKycDocument::TYPES, true)) {
            throw ValidationException::withMessages([
                'document_type' => 'Unsupported KYC document type.',
            ]);
        }

        $path = $file->store('marketplace/kyc/'.$seller->id, 'local');

        return DB::transaction(function () use ($seller, $documentType, $documentNumber, $path) {
            $doc = SellerKycDocument::query()->create([
                'seller_id' => $seller->id,
                'document_type' => $documentType,
                'document_number' => $documentNumber ? trim($documentNumber) : null,
                'file_path' => $path,
                'status' => SellerKycDocument::STATUS_PENDING,
            ]);

            $seller->forceFill(['kyc_status' => 'pending'])->save();

            HookManager::fire('marketplace.seller.kyc_submitted', [
                'seller_id' => $seller->id,
                'document' => $doc->toArray(),
            ]);

            return $doc;
        });
    }

    public function review(SellerKycDocument $document, string $action, ?int $adminId = null, ?string $reason = null): SellerKycDocument
    {
        if (! in_array($action, ['approve', 'reject'], true)) {
            throw ValidationException::withMessages(['action' => 'Invalid KYC review action.']);
        }
        if ($action === 'reject' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }

        return DB::transaction(function () use ($document, $action, $adminId, $reason) {
            $locked = SellerKycDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $seller = Seller::query()->whereKey($locked->seller_id)->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'status' => $action === 'approve' ? SellerKycDocument::STATUS_APPROVED : SellerKycDocument::STATUS_REJECTED,
                'rejection_reason' => $action === 'reject' ? trim((string) $reason) : null,
                'reviewed_by' => $adminId,
                'reviewed_at' => now(),
            ])->save();

            if ($action === 'approve') {
                $hasPending = SellerKycDocument::query()
                    ->where('seller_id', $seller->id)
                    ->where('status', SellerKycDocument::STATUS_PENDING)
                    ->exists();
                if (! $hasPending) {
                    $seller->forceFill([
                        'kyc_status' => 'verified',
                        'kyc_verified_at' => now(),
                    ])->save();
                }
            } else {
                $seller->forceFill([
                    'kyc_status' => 'rejected',
                    'kyc_verified_at' => null,
                ])->save();
            }

            $fresh = $locked->fresh();
            HookManager::fire('marketplace.seller.kyc_reviewed', [
                'seller_id' => $seller->id,
                'action' => $action,
                'document' => $fresh->toArray(),
            ]);

            return $fresh;
        });
    }
}
