<?php
declare(strict_types=1);

namespace Bulbula\Services;

use Bulbula\Core\Cache;
use Bulbula\Core\Database;
use Bulbula\Core\Logger;
use Bulbula\Repositories\AreaRepository;
use Bulbula\Repositories\TaxonomyRepository;
use Throwable;

final class ReferenceDataService
{
    public function __construct(
        private readonly TaxonomyRepository $taxonomy=new TaxonomyRepository(),
        private readonly AreaRepository $areas=new AreaRepository(),
        private readonly AuditService $audit=new AuditService()
    ) {}

    public function saveCategory(array $input,int $staffId): array
    {
        $id=(int)($input['id']??0);$before=$id>0?$this->taxonomy->findById($id):null;
        if($id>0 && $before===null)return ['ok'=>false,'error'=>'Category not found.'];
        $name=trim((string)($input['name_en']??''));$slug=strtolower(trim((string)($input['slug']??'')));
        if($name==='' || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/',$slug)!==1)return ['ok'=>false,'error'=>'A clear English name and lowercase hyphenated slug are required.'];
        $parentId=!empty($input['parent_id'])?(int)$input['parent_id']:null;$active=!empty($input['is_active']);
        if($parentId===$id)return ['ok'=>false,'error'=>'A category cannot be its own parent.'];
        $parent=$parentId?$this->taxonomy->findById($parentId):null;
        if($parentId && ($parent===null || (int)$parent['depth_level']!==1))return ['ok'=>false,'error'=>'Subcategories require an existing level-one parent.'];
        if($active && $parent!==null && empty($parent['is_active']))return ['ok'=>false,'error'=>'Activate the parent category before activating this subcategory.'];
        $children=$id>0?(int)Database::fetchOne('SELECT COUNT(*) AS n FROM categories WHERE parent_id=:id',[':id'=>$id])['n']:0;
        if($children>0 && $parentId!==null)return ['ok'=>false,'error'=>'A category with children cannot become a subcategory.'];
        if(!$active && $id>0){
            $assigned=(int)Database::fetchOne('SELECT (SELECT COUNT(*) FROM businesses WHERE primary_category_id=:cat_primary) + (SELECT COUNT(*) FROM business_secondary_categories WHERE category_id=:cat_secondary) AS n',[':cat_primary'=>$id,':cat_secondary'=>$id])['n'];
            $activeChildren=(int)Database::fetchOne('SELECT COUNT(*) AS n FROM categories WHERE parent_id=:id AND is_active=1',[':id'=>$id])['n'];
            if($assigned>0 || $activeChildren>0)return ['ok'=>false,'error'=>'Reassign Businesses and deactivate child categories before deactivating this category.'];
        }
        $aliases=$this->parseAliases((string)($input['aliases']??''));if(isset($aliases['error']))return ['ok'=>false,'error'=>$aliases['error']];
        $duplicate=Database::fetchOne('SELECT id FROM categories WHERE (LOWER(slug)=LOWER(:slug) OR LOWER(name_en)=LOWER(:name)) AND id<>:id LIMIT 1',[':slug'=>$slug,':name'=>$name,':id'=>$id]);
        if($duplicate!==null)return ['ok'=>false,'error'=>'Category name or slug duplicates an existing controlled term.'];
        if(!$this->aliasesAvailable('category_aliases','category_id',$aliases['items'],$id))return ['ok'=>false,'error'=>'An alias is already assigned to another category.'];
        $pdo=Database::pdo();try{$pdo->beginTransaction();
            $saved=$this->taxonomy->saveCategory(['id'=>$id?:null,'parent_id'=>$parentId,'slug'=>$slug,'name_en'=>$name,'name_am'=>trim((string)($input['name_am']??'')),'description_en'=>trim((string)($input['description_en']??'')),'icon_key'=>trim((string)($input['icon_key']??'grid')),'display_order'=>(int)($input['display_order']??0),'is_active'=>$active]);
            Database::execute('DELETE FROM category_aliases WHERE category_id=:id',[':id'=>$saved]);foreach($aliases['items'] as $alias)Database::insert('INSERT INTO category_aliases(category_id,alias_term,language_code) VALUES(:id,:term,:lang)',[':id'=>$saved,':term'=>$alias['term'],':lang'=>$alias['lang']]);
            $after=$this->taxonomy->findById($saved);$this->audit->logStaffAction($staffId,$id?'CATEGORY_UPDATED':'CATEGORY_CREATED','category',$saved,$before,$after);
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();return ['ok'=>false,'error'=>'Category change was rejected; verify uniqueness and hierarchy.'];}
        Cache::invalidateTags(['categories','branches']);return ['ok'=>true,'id'=>$saved];
    }

    /**
     * Point a category at an uploaded cover image (or clear it with null).
     * The public site falls back to the stock artwork only when this is empty.
     */
    public function setCategoryImage(int $categoryId, ?string $path, int $staffId): array
    {
        $before = $this->taxonomy->findById($categoryId);
        if ($before === null) return ['ok' => false, 'error' => 'Category not found.'];

        $path = $path !== null ? trim($path) : null;
        if ($path === '') $path = null;
        if ($path !== null) {
            $key = \Bulbula\Services\MediaStore::keyFromPath($path);
            if ($key === null || !str_starts_with($key, 'categories/')) {
                return ['ok' => false, 'error' => 'The image path is not a category upload.'];
            }
        }

        $previous = (string) ($before['image_path'] ?? '');
        Database::execute('UPDATE categories SET image_path = :path, updated_at = CURRENT_TIMESTAMP WHERE id = :id', [':path' => $path, ':id' => $categoryId]);
        if ($previous !== '' && $previous !== (string) $path) {
            $this->removeCategoryFile($previous);
        }
        $this->audit->logStaffAction($staffId, $path === null ? 'CATEGORY_IMAGE_REMOVED' : 'CATEGORY_IMAGE_SET', 'category', $categoryId,
            ['image_path' => $before['image_path'] ?? null], ['image_path' => $path]);
        Cache::invalidateTags(['categories', 'branches']);

        return ['ok' => true, 'image_path' => $path];
    }

    /** Deletes a replaced category image, but only inside the media storage root. */
    private function removeCategoryFile(string $path): void
    {
        $key = \Bulbula\Services\MediaStore::keyFromPath($path);
        if ($key === null || !str_starts_with($key, 'categories/')) return;
        \Bulbula\Services\MediaStore::delete($path);
    }

    /**
     * Removes a category or subcategory. Refused while anything still references it:
     * subcategories, listings (primary or secondary category) and sponsored campaigns.
     */
    public function deleteCategory(array $input, int $staffId): array
    {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            return ['ok' => false, 'error' => 'Choose a category to delete.'];
        }
        $before = $this->taxonomy->findById($id);
        if ($before === null) {
            return ['ok' => false, 'error' => 'Category not found.'];
        }
        if (mb_strtolower(trim((string) ($input['confirm_slug'] ?? ''))) !== mb_strtolower(trim((string) $before['slug']))) {
            return ['ok' => false, 'error' => 'Type the exact slug "' . $before['slug'] . '" to confirm the deletion.'];
        }
        if ((string) ($input['confirm_delete'] ?? '') !== '1') {
            return ['ok' => false, 'error' => 'Tick the confirmation box before deleting.'];
        }

        $pdo = null;
        try {
            $children = (int) Database::fetchOne('SELECT COUNT(*) AS n FROM categories WHERE parent_id=:id', [':id' => $id])['n'];
            if ($children > 0) {
                return ['ok' => false, 'error' => 'This category still has ' . $children . ' subcategor' . ($children === 1 ? 'y' : 'ies') . '. Delete or move them first.'];
            }
            $assigned = (int) Database::fetchOne(
                'SELECT (SELECT COUNT(*) FROM businesses WHERE primary_category_id=:cat_primary) '
                . '+ (SELECT COUNT(*) FROM business_secondary_categories WHERE category_id=:cat_secondary) AS n',
                [':cat_primary' => $id, ':cat_secondary' => $id]
            )['n'];
            if ($assigned > 0) {
                return ['ok' => false, 'error' => $assigned . ' listing' . ($assigned === 1 ? '' : 's') . ' still use this category. Move them to another category first.'];
            }
            $campaigns = (int) Database::fetchOne('SELECT COUNT(*) AS n FROM sponsorship_campaigns WHERE target_category_id=:id', [':id' => $id])['n'];
            if ($campaigns > 0) {
                return ['ok' => false, 'error' => $campaigns . ' sponsored campaign' . ($campaigns === 1 ? '' : 's') . ' target this category. Retarget or end them first.'];
            }

            $pdo = Database::pdo();
            $pdo->beginTransaction();
            Database::execute('DELETE FROM category_aliases WHERE category_id=:id', [':id' => $id]);
            Database::execute('DELETE FROM categories WHERE id=:id', [':id' => $id]);
            $this->audit->logStaffAction($staffId, 'CATEGORY_DELETED', 'category', $id, $before, null);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo !== null && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Category delete failed', ['category_id' => $id, 'exception' => $e::class, 'message' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'The category could not be deleted. Nothing was changed.'];
        }

        Cache::invalidateTags(['categories', 'branches']);
        return ['ok' => true, 'id' => $id];
    }

    public function saveArea(array $input,int $staffId): array
    {
        $id=(int)($input['id']??0);$before=$id>0?$this->areas->findById($id):null;if($id>0&&$before===null)return ['ok'=>false,'error'=>'Area not found.'];
        $name=trim((string)($input['name_en']??''));$slug=strtolower(trim((string)($input['slug']??'')));$sub=trim((string)($input['sub_city_en']??'Bole'));
        if($name===''||$sub===''||preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/',$slug)!==1)return ['ok'=>false,'error'=>'Area name, sub-city, and lowercase hyphenated slug are required.'];
        $lat=$input['center_latitude']??null;$lng=$input['center_longitude']??null;if(($lat!==''&&!is_numeric($lat))||($lng!==''&&!is_numeric($lng))||($lat!==''&&((float)$lat < -90||(float)$lat>90))||($lng!==''&&((float)$lng < -180||(float)$lng>180)))return ['ok'=>false,'error'=>'Coordinates are outside valid latitude/longitude ranges.'];
        $active=!empty($input['is_active']);if(!$active&&$id>0){$assigned=(int)Database::fetchOne('SELECT COUNT(*) AS n FROM branches WHERE area_id=:id',[':id'=>$id])['n'];if($assigned>0)return ['ok'=>false,'error'=>'Reassign all Branches before deactivating this area.'];}
        $aliases=$this->parseAliases((string)($input['aliases']??''));if(isset($aliases['error']))return ['ok'=>false,'error'=>$aliases['error']];
        if(Database::fetchOne('SELECT id FROM areas WHERE (LOWER(slug)=LOWER(:slug) OR LOWER(name_en)=LOWER(:name)) AND id<>:id LIMIT 1',[':slug'=>$slug,':name'=>$name,':id'=>$id])!==null)return ['ok'=>false,'error'=>'Area name or slug duplicates an existing controlled location.'];
        if(!$this->aliasesAvailable('area_aliases','area_id',$aliases['items'],$id))return ['ok'=>false,'error'=>'An alias is already assigned to another area.'];
        $pdo=Database::pdo();try{$pdo->beginTransaction();
            $saved=$this->areas->saveArea(['id'=>$id?:null,'slug'=>$slug,'name_en'=>$name,'name_am'=>trim((string)($input['name_am']??'')),'sub_city_en'=>$sub,'sub_city_am'=>trim((string)($input['sub_city_am']??'')),'center_latitude'=>$lat,'center_longitude'=>$lng,'is_launch_area'=>!empty($input['is_launch_area']),'is_active'=>$active,'display_order'=>(int)($input['display_order']??0)]);
            Database::execute('DELETE FROM area_aliases WHERE area_id=:id',[':id'=>$saved]);foreach($aliases['items'] as $alias)Database::insert('INSERT INTO area_aliases(area_id,alias_term,language_code) VALUES(:id,:term,:lang)',[':id'=>$saved,':term'=>$alias['term'],':lang'=>$alias['lang']]);
            $after=$this->areas->findById($saved);$this->audit->logStaffAction($staffId,$id?'AREA_UPDATED':'AREA_CREATED','area',$saved,$before,$after);$pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();return ['ok'=>false,'error'=>'Area change was rejected; verify uniqueness and assignments.'];}
        Cache::invalidateTags(['areas','branches']);return ['ok'=>true,'id'=>$saved];
    }

    private function parseAliases(string $raw): array
    {
        $items=[];$seen=[];foreach(preg_split('/[\r\n,]+/u',$raw)?:[] as $line){$line=trim($line);if($line==='')continue;$lang='en';if(preg_match('/^(en|am|translit):(.*)$/u',$line,$m)){$lang=$m[1];$line=trim($m[2]);}if($line===''||mb_strlen($line)>120)return ['error'=>'Aliases must contain 1–120 characters.'];$key=mb_strtolower($line);if(isset($seen[$key]))continue;$seen[$key]=true;$items[]=['term'=>$line,'lang'=>$lang];}
        if(count($items)>20)return ['error'=>'Use no more than 20 aliases per reference item.'];return ['items'=>$items];
    }
    /**
     * Both identifiers are fixed by the caller's whitelist, never by input: the
     * SQL text is chosen from a closed map instead of interpolated.
     */
    private function aliasesAvailable(string $table,string $column,array $aliases,int $id): bool
    {
        $sql = match ($table.'.'.$column) {
            'category_aliases.category_id' => 'SELECT category_id AS owner FROM category_aliases WHERE LOWER(alias_term) = LOWER(:term) LIMIT 1',
            'area_aliases.area_id'         => 'SELECT area_id AS owner FROM area_aliases WHERE LOWER(alias_term) = LOWER(:term) LIMIT 1',
            default                        => null,
        };
        if ($sql === null) return false;
        foreach($aliases as $alias){$row=Database::fetchOne($sql,[':term'=>$alias['term']]);if($row!==null&&(int)$row['owner']!==$id)return false;}return true;
    }
}
