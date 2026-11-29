<?php
declare(strict_types=1);

namespace Bulbula\Services;

use Bulbula\Core\Cache;
use Bulbula\Core\Database;
use Bulbula\Repositories\BranchRepository;
use Bulbula\Repositories\MediaRepository;
use Bulbula\Repositories\PermissionRepository;
use Throwable;

final class MediaLifecycleService
{
    public function __construct(
        private readonly BranchRepository $branchRepo=new BranchRepository(),
        private readonly MediaRepository $mediaRepo=new MediaRepository(),
        private readonly PermissionRepository $permissionRepo=new PermissionRepository(),
        private readonly MediaUploadService $files=new MediaUploadService(),
        private readonly AuditService $audit=new AuditService()
    ) {}

    /**
     * Add one or more photos to a listing (multiple files per upload).
     *
     * The first photo on an empty listing becomes the cover; library photos
     * follow in the order they were chosen. Each file fails independently, so a
     * single bad image never discards the rest of the batch.
     *
     * @param array<int, array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int}> $files
     * @return array{ok:bool,added:int,ids:array<int,int>,errors:array<int,string>,error?:string,total?:int}
     */
    public function addPhotos(int $branchId, array $files, string $altText, int $staffId, int $maxActive = 12): array
    {
        $branch = $this->branchRepo->findByIdForStaff($branchId);
        if ($branch === null) return ['ok' => false, 'added' => 0, 'ids' => [], 'errors' => [], 'error' => 'That listing no longer exists.'];

        $permission = $this->permissionRepo->findActiveForBusiness((int) $branch['business_id']);
        if ($permission === null) {
            return ['ok' => false, 'added' => 0, 'ids' => [], 'errors' => [], 'error' => 'This listing has no granted authority record, so photos cannot be attached to it.'];
        }

        $existing = $this->mediaRepo->listActiveForBranch($branchId);
        $slots = $maxActive - count($existing);
        if ($slots <= 0) {
            return ['ok' => false, 'added' => 0, 'ids' => [], 'errors' => [], 'error' => 'This listing already holds ' . $maxActive . ' photos. Remove one before adding another.'];
        }

        $altBase = mb_substr(trim($altText), 0, 160);
        if ($altBase === '') $altBase = (string) ($branch['branch_name_en'] ?? 'Listing photo');

        $hasCover = false;
        foreach ($existing as $asset) {
            if ((string) ($asset['media_type'] ?? '') === 'COVER') $hasCover = true;
        }

        $order = $this->mediaRepo->nextDisplayOrder($branchId);
        $added = 0;
        $ids = [];
        $errors = [];

        foreach ($files as $file) {
            if ($added >= $slots) {
                $errors[] = 'Only ' . $maxActive . ' photos are allowed per listing; the remaining files were skipped.';
                break;
            }
            if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;

            $processed = $this->files->process($file, $branchId);
            if (empty($processed['ok'])) {
                $name = (string) ($file['name'] ?? 'That file');
                $errors[] = $name . ': ' . (string) ($processed['error'] ?? 'upload rejected.');
                continue;
            }

            try {
                $id = $this->mediaRepo->insertAsset([
                    'business_id' => (int) $branch['business_id'],
                    'branch_id' => $branchId,
                    'permission_id' => (int) $permission['id'],
                    'media_type' => $hasCover ? 'GALLERY_PHOTO' : 'COVER',
                    'file_path' => (string) $processed['file_path'],
                    'width' => (int) $processed['width'],
                    'height' => (int) $processed['height'],
                    'size' => (int) $processed['size'],
                    'alt_text_en' => $altBase,
                    'display_order' => $order,
                    'staff_id' => $staffId,
                ]);
            } catch (Throwable $e) {
                $this->files->deleteProcessed((string) $processed['file_path']);
                error_log('Photo insert failed: ' . $e->getMessage());
                $errors[] = (string) ($file['name'] ?? 'A photo') . ': could not be saved.';
                continue;
            }

            $hasCover = true;
            $order++;
            $added++;
            $ids[] = $id;
        }

        if ($added > 0) {
            $this->audit->logStaffAction(
                $staffId,
                'PERMITTED_MEDIA_ADDED',
                'branch',
                $branchId,
                null,
                ['added_media_ids' => $ids, 'permission_id' => (int) $permission['id']],
                $added . ' photo' . ($added === 1 ? '' : 's') . ' added to the listing.'
            );
            try { Cache::invalidateTags(['branches']); } catch (Throwable) {}
        }

        return [
            'ok' => $added > 0,
            'added' => $added,
            'ids' => $ids,
            'errors' => $errors,
            'total' => count($existing) + $added,
            'error' => $added === 0 ? ($errors[0] ?? 'No photo was received.') : null,
        ];
    }

    public function remove(int $branchId,int $mediaId,string $reason,int $staffId): array
    {
        if (mb_strlen(trim($reason))<10) return ['ok'=>false,'error'=>'A removal reason of at least 10 characters is required.'];
        $asset=$this->mediaRepo->findActiveForBranch($mediaId,$branchId);
        if ($asset===null) return ['ok'=>false,'error'=>'Active Branch media was not found.'];
        $token=$this->files->quarantine((string)$asset['file_path']);
        if ($token===null) return ['ok'=>false,'error'=>'Media file could not be secured for removal.'];
        $pdo=Database::pdo();
        try {
            $pdo->beginTransaction();$this->mediaRepo->deactivateIds([$mediaId]);
            $this->audit->logStaffAction($staffId,'PERMITTED_MEDIA_REMOVED','media_asset',$mediaId,['is_active'=>1],['is_active'=>0,'branch_id'=>$branchId],trim($reason));
            $pdo->commit();
        } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();$this->files->restoreQuarantine($token);return ['ok'=>false,'error'=>'Media removal failed without changing the asset.']; }
        $this->files->purgeQuarantine($token);Cache::invalidateTags(['branches']);return ['ok'=>true];
    }

    public function revokePermission(int $branchId,string $reason,int $staffId): array
    {
        $reason=trim($reason);if(mb_strlen($reason)<10)return ['ok'=>false,'error'=>'A permission-withdrawal reason of at least 10 characters is required.'];
        $branch=$this->branchRepo->findByIdForStaff($branchId);if($branch===null)return ['ok'=>false,'error'=>'Branch not found.'];
        $permissionId=(int)($branch['active_permission_id']??0);$permission=$this->permissionRepo->findById($permissionId);
        if($permission===null || (string)$permission['status']!=='GRANTED' || (int)$permission['business_id']!==(int)$branch['business_id'])return ['ok'=>false,'error'=>'No active granted permission is attached to this Business.'];
        $assets=$this->mediaRepo->listActiveByPermission($permissionId);$tokens=$this->quarantineAll($assets);
        if($tokens===null)return ['ok'=>false,'error'=>'Permission withdrawal stopped because all affected media could not be secured.'];
        $pdo=Database::pdo();
        try {
            $pdo->beginTransaction();
            Database::execute("UPDATE business_permissions SET status='REVOKED',revoked_at=CURRENT_TIMESTAMP,revocation_reason=:reason WHERE id=:id AND status='GRANTED'",[':reason'=>$reason,':id'=>$permissionId]);
            Database::execute("UPDATE branches SET active_permission_id=NULL,publication_status='UNPUBLISHED',is_verified=0,last_verified_at=NULL,updated_at=CURRENT_TIMESTAMP WHERE business_id=:business",[':business'=>(int)$branch['business_id']]);
            Database::execute("UPDATE businesses SET lifecycle_status='UNPUBLISHED',updated_at=CURRENT_TIMESTAMP WHERE id=:business",[':business'=>(int)$branch['business_id']]);
            $this->mediaRepo->deactivateIds(array_column($assets,'id'));
            $this->audit->logStaffAction($staffId,'BUSINESS_PERMISSION_REVOKED','business_permission',$permissionId,['status'=>'GRANTED'],['status'=>'REVOKED','business_id'=>(int)$branch['business_id'],'deactivated_media_ids'=>array_map('intval',array_column($assets,'id'))],$reason);
            $pdo->commit();
        } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$this->restoreAll($tokens);return ['ok'=>false,'error'=>'Permission withdrawal failed without changing publication or media.'];}
        $this->purgeAll($tokens);Cache::invalidateTags(['branches','businesses']);return ['ok'=>true,'media_removed'=>count($assets)];
    }

    private function quarantineAll(array $assets): ?array
    {
        $tokens=[];foreach($assets as $asset){$token=$this->files->quarantine((string)$asset['file_path']);if($token===null){$this->restoreAll($tokens);return null;}$tokens[]=$token;}return $tokens;
    }
    private function restoreAll(array $tokens): void {foreach(array_reverse($tokens) as $token)$this->files->restoreQuarantine($token);}
    private function purgeAll(array $tokens): void {foreach($tokens as $token)$this->files->purgeQuarantine($token);}
}
