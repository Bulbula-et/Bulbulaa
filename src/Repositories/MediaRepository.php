<?php
declare(strict_types=1);

namespace Bulbula\Repositories;

use Bulbula\Core\Database;

final class MediaRepository
{
    public function listActiveForBranch(int $branchId): array
    {
        return Database::fetchAll('SELECT * FROM media_assets WHERE branch_id=:branch AND is_active=1 ORDER BY display_order,id', [':branch'=>$branchId]);
    }

    public function findActiveForBranch(int $mediaId, int $branchId): ?array
    {
        return Database::fetchOne('SELECT * FROM media_assets WHERE id=:id AND branch_id=:branch AND is_active=1 LIMIT 1', [':id'=>$mediaId,':branch'=>$branchId]);
    }

    public function listActiveByPermission(int $permissionId): array
    {
        return Database::fetchAll('SELECT * FROM media_assets WHERE permission_id=:permission AND is_active=1 ORDER BY id', [':permission'=>$permissionId]);
    }

    public function deactivateIds(array $ids): void
    {
        $ids=array_values(array_filter(array_map('intval',$ids),static fn(int $id):bool=>$id>0));
        if ($ids===[]) return;
        Database::execute('UPDATE media_assets SET is_active=0 WHERE id IN ('.implode(',',$ids).')');
    }

    /** Next free slot in the listing's photo order. */
    public function nextDisplayOrder(int $branchId): int
    {
        $row = Database::fetchOne(
            'SELECT COALESCE(MAX(display_order), 0) + 1 AS nxt FROM media_assets WHERE branch_id = :branch AND is_active = 1',
            [':branch' => $branchId]
        );
        return max(1, (int) ($row['nxt'] ?? 1));
    }

    /**
     * Store one photo. The type is limited to the values the schema accepts so
     * a caller can never write an invalid enum into the record.
     */
    public function insertAsset(array $data): int
    {
        $allowed = ['COVER', 'GALLERY_PHOTO', 'INTERIOR', 'EXTERIOR', 'LOGO'];
        $type = strtoupper((string) ($data['media_type'] ?? 'GALLERY_PHOTO'));
        if (!in_array($type, $allowed, true)) $type = 'GALLERY_PHOTO';

        return Database::insert(
            'INSERT INTO media_assets (business_id,branch_id,permission_id,media_type,file_path,width_px,height_px,file_size_bytes,alt_text_en,display_order,is_active,uploaded_by_staff_id)
             VALUES (:business,:branch,:permission,:type,:path,:width,:height,:bytes,:alt,:order,1,:staff)',
            [
                ':business' => (int) $data['business_id'],
                ':branch' => (int) $data['branch_id'],
                ':permission' => (int) $data['permission_id'],
                ':type' => $type,
                ':path' => (string) $data['file_path'],
                ':width' => (int) $data['width'],
                ':height' => (int) $data['height'],
                ':bytes' => (int) $data['size'],
                ':alt' => mb_substr((string) $data['alt_text_en'], 0, 220),
                ':order' => (int) ($data['display_order'] ?? 1),
                ':staff' => (int) $data['staff_id'],
            ]
        );
    }

    public function insertBranchCover(array $data): int
    {
        $data['media_type'] = 'COVER';
        $data['display_order'] = 1;
        return $this->insertAsset($data);
    }
}
