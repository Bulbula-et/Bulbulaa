<?php
declare(strict_types=1);

namespace Bulbula\Controllers\Staff;

use Bulbula\Core\Csrf;
use Bulbula\Core\Logger;
use Bulbula\Core\Request;
use Bulbula\Core\Response;
use Bulbula\Core\Session;
use Bulbula\Core\View;
use Bulbula\Repositories\TaxonomyRepository;
use Bulbula\Services\MediaUploadService;
use Bulbula\Services\ReferenceDataService;
use Bulbula\Services\StaffAuthService;
use Throwable;

final class TaxonomyController
{
    public function __construct(private readonly StaffAuthService $staffAuth=new StaffAuthService(),private readonly TaxonomyRepository $taxonomyRepo=new TaxonomyRepository(),private readonly ReferenceDataService $referenceData=new ReferenceDataService(),private readonly MediaUploadService $uploads=new MediaUploadService()){}
    public function index(Request $request): Response
    {
        $categories=$this->taxonomyRepo->getFullTree(false);
        foreach($categories as &$category){$category['aliases']=$this->taxonomyRepo->aliasesFor((int)$category['id']);foreach($category['subcategories'] as &$sub)$sub['aliases']=$this->taxonomyRepo->aliasesFor((int)$sub['id']);unset($sub);}unset($category);
        return Response::html(View::render('staff/taxonomy',[
            'pageTitle'=>'Taxonomy Catalogue — Staff Console',
            'activeNav'=>'taxonomy',
            'staff'=>$this->staffAuth->currentStaff(),
            'categories'=>$categories,
            // Lets the editor say plainly that cover images need the migration,
            // instead of offering a file field that could not store anything.
            'imageColumnReady'=>\Bulbula\Core\Database::columnExists('categories','image_path'),
        ], 'staff'));
    }
    public function save(Request $request): Response
    {
        if(!Csrf::verify((string)$request->input('_csrf',''))){Session::flash('error','Security token expired.');return Response::redirect('/staff/taxonomy');}

        $staff = $this->staffAuth->currentStaff();
        $staffId = (int) ($staff['id'] ?? 0);
        try { $result = $this->referenceData->saveCategory((array) $request->input(), $staffId); }
        catch (Throwable $e) {
            Logger::exception($e, ['action' => 'taxonomy.save', 'category_id' => (int) $request->input('id', 0)]);
            $result = ['ok' => false, 'error' => 'The category was not saved: ' . $e->getMessage()];
        }

        if (!$result['ok']) {
            Session::flash('error', (string) $result['error']);
            return Response::redirect('/staff/taxonomy');
        }

        // Optional cover image, handled after the row exists so a new category
        // can receive one in the same submission.
        $categoryId = (int) ($result['id'] ?? 0);
        $file = $request->file('category_image');
        $hasFile = is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $imageNote = '';

        try {
            if ($hasFile && $categoryId > 0) {
                $processed = $this->uploads->process($file, $categoryId, 'categories');
                if (!empty($processed['ok'])) {
                    $saved = $this->referenceData->setCategoryImage($categoryId, (string) $processed['file_path'], $staffId);
                    $imageNote = !empty($saved['ok']) ? ' Cover image saved.' : ' The image could not be attached.';
                } else {
                    $imageNote = ' The category was saved, but the image was rejected.';
                    Session::flash('error', 'Category saved. Image rejected: ' . (string) ($processed['error'] ?? 'unknown reason'));
                }
            } elseif ($categoryId > 0 && (string) $request->input('remove_image', '') === '1') {
                $this->referenceData->setCategoryImage($categoryId, null, $staffId);
                $imageNote = ' Cover image removed.';
            }
        } catch (Throwable $e) {
            // Typically the categories.image_path column is missing: the code is
            // ahead of the database.
            Logger::exception($e, ['action' => 'taxonomy.image', 'category_id' => $categoryId]);
            $imageNote = '';
            Session::flash('error', 'Category saved, but the image could not be stored. Run php database/migrate.php migrate to add the category image column.');
        }

        Session::flash('success', 'Controlled category saved and caches refreshed.' . $imageNote);
        return Response::redirect('/staff/taxonomy');
    }

    public function destroy(Request $request): Response
    {
        if(!Csrf::verify((string)$request->input('_csrf',''))){Session::flash('error','Security token expired.');return Response::redirect('/staff/taxonomy');}
        try{$staff=$this->staffAuth->currentStaff();$result=$this->referenceData->deleteCategory((array)$request->input(),(int)($staff['id']??0));}
        catch(Throwable $e){Logger::exception($e,['action'=>'taxonomy.destroy','category_id'=>(int)$request->input('id',0)]);$result=['ok'=>false,'error'=>'The category was not deleted: '.$e->getMessage()];}
        Session::flash($result['ok']?'success':'error',$result['ok']?'Category deleted and caches refreshed.':(string)$result['error']);return Response::redirect('/staff/taxonomy');
    }
}
