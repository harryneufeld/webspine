<?php
declare(strict_types=1);
// Upload requests, form guard file rules and the uploads plugin, in a disposable process.
require dirname(__DIR__).'/bootstrap.php';
require dirname(__DIR__).'/plugins/uploads/bootstrap.php';
use Webspine\{Request,Response,HttpError,UploadedFile};
use Webspine\Forms\{FormGuard,FormResult};
use Webspine\Uploads\UploadStore;
$source=dirname(__DIR__,2);$root=$source.'/storage/uploads-test-'.bin2hex(random_bytes(6));$results=[];
// Session checks must run before any output, so results print at the end.
function verify(bool $ok,string $name):void{global $results;if(!$ok)throw new RuntimeException($name);$results[]=$name;}
function removeTree(string $path,string $base):void{
    if(!str_starts_with(realpath($path)?:'',realpath($base).DIRECTORY_SEPARATOR))throw new RuntimeException('Unsafe fixture cleanup.');
    foreach(new DirectoryIterator($path) as $entry){if($entry->isDot())continue;if($entry->isDir()&&!$entry->isLink())removeTree($entry->getPathname(),$base);else unlink($entry->getPathname());}rmdir($path);
}
function invalid(callable $build):bool{try{$build();return false;}catch(InvalidArgumentException){return true;}}
function status(callable $build):?int{try{$build();return null;}catch(HttpError $e){return $e->status;}}
const PDF="%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
function upload(string $root,string $bytes,string $name='cv.pdf'):UploadedFile{
    $path=$root.'/tmp/'.bin2hex(random_bytes(8));file_put_contents($path,$bytes);
    return new UploadedFile($path,$name,strlen($bytes),'application/pdf');
}
function multipart(array $fields,array $files,string $ip='203.0.113.7'):Request{
    return new Request('POST','/apply',['Content-Type'=>'multipart/form-data; boundary=x'],'',$ip,$fields,$files);
}
function guard(string $root,array $options=[]):FormGuard{
    return new FormGuard($root,'apply',$options+['path'=>'/apply','fields'=>['name'],'secure_cookie'=>false,'max_attempts'=>1000,
        'files'=>['cv'=>['max_bytes'=>1024,'types'=>['application/pdf'],'required'=>true]]]);
}
function token(FormGuard $guard):string{$seen=null;$guard->show(function(FormResult $form)use(&$seen):Response{$seen=$form->token;return new Response('form');});return $seen;}
function submit(FormGuard $guard,Request $request,?callable $work=null):FormResult{
    $seen=null;$guard->submit($request,function(FormResult $form)use(&$seen,$work):Response{$seen=$form;if($work)$work($form);return new Response('done');});return $seen;
}
try{
    mkdir($root.'/tmp',0700,true);mkdir($root.'/storage',0700,true);
    // Request
    verify(Request::uploadLimit([])===0&&Request::uploadLimit(['uploads'=>['max_request_bytes'=>10485760]])===10485760,'Uploads are off unless configured');
    foreach([65536,104857601,'10M',-1] as $bad)verify(invalid(fn()=>Request::uploadLimit(['uploads'=>['max_request_bytes'=>$bad]])),'Invalid upload limit is refused: '.json_encode($bad));
    verify(Request::iniBytes('8M')===8388608&&Request::iniBytes('512k')===524288&&Request::iniBytes('0')===0&&Request::iniBytes('junk')===0,'PHP size settings are read in bytes');
    verify(status(fn()=>(new Request('POST','/',['Content-Type'=>'multipart/form-data'],'body'))->form())===415,'Multipart without upload support still returns 415');
    $file=upload($root,PDF);
    $request=multipart(['name'=>'Ada'],['cv'=>[$file]]);
    verify($request->form()===['name'=>'Ada']&&$request->files()['cv'][0]===$file,'Parsed multipart fields and files are exposed');
    verify(invalid(fn()=>new Request('POST','/',['Content-Type'=>'application/json'],'',null,[],[]))&&invalid(fn()=>multipart([],['cv'=>$file]))&&invalid(fn()=>multipart([],['cv'=>[]])),'Parsed parts need a multipart request and lists of uploads');
    verify(status(fn()=>multipart(array_fill_keys(array_map(fn($i)=>'f'.$i,range(1,101)),'x'),[]))===400&&status(fn()=>multipart(['a'=>1],[]))===400,'Multipart fields keep the field limit and string values');
    $saved=$_SERVER;
    try{
        $_SERVER=['REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/apply','CONTENT_TYPE'=>'multipart/form-data; boundary=x'];
        verify(status(fn()=>Request::fromGlobals(1048576))===411,'An upload without a content length is refused');
        $_SERVER['CONTENT_LENGTH']='1048577';
        verify(status(fn()=>Request::fromGlobals(1048576))===413,'An upload above the configured limit is refused');
        $_SERVER['CONTENT_LENGTH']='70000';
        verify(status(fn()=>Request::fromGlobals())===413,'Without upload support the 64 KiB limit still applies to multipart');
        $postMax=Request::iniBytes((string)ini_get('post_max_size'));
        if($postMax>0&&$postMax<Request::MAX_UPLOAD_REQUEST){$_SERVER['CONTENT_LENGTH']=(string)($postMax+1);verify(status(fn()=>Request::fromGlobals(Request::MAX_UPLOAD_REQUEST))===413,'A body above post_max_size is refused instead of arriving empty');}
        $_SERVER['CONTENT_LENGTH']='500';$_POST=['name'=>'Ada'];
        $_FILES=['cv'=>['name'=>'cv.pdf','type'=>'application/pdf','tmp_name'=>$root.'/tmp/forged','error'=>UPLOAD_ERR_OK,'size'=>10]];
        verify(status(fn()=>Request::fromGlobals(1048576))===400,'A temporary path PHP did not upload is refused');
        $_FILES=['cv'=>['name'=>'','type'=>'','tmp_name'=>'','error'=>UPLOAD_ERR_NO_FILE,'size'=>0],'big'=>['name'=>['a'],'type'=>[''],'tmp_name'=>[''],'error'=>[UPLOAD_ERR_NO_FILE],'size'=>[0]]];
        $empty=Request::fromGlobals(1048576);
        verify($empty->files()===[]&&$empty->form()===['name'=>'Ada'],'Empty file inputs are left out');
        $_FILES=['cv'=>['name'=>'cv.pdf','type'=>'','tmp_name'=>'','error'=>UPLOAD_ERR_INI_SIZE,'size'=>0]];
        verify(status(fn()=>Request::fromGlobals(1048576))===413,'A file above upload_max_filesize returns 413');
        $_FILES=['cv'=>['name'=>'cv.pdf','type'=>'','tmp_name'=>'','error'=>UPLOAD_ERR_PARTIAL,'size'=>0]];
        verify(status(fn()=>Request::fromGlobals(1048576))===400,'A partial upload returns 400');
        $_FILES=['cv'=>['name'=>['x'=>['a']],'type'=>['x'=>['']],'tmp_name'=>['x'=>['']],'error'=>['x'=>[0]],'size'=>['x'=>[1]]]];
        verify(status(fn()=>Request::fromGlobals(1048576))===400,'Nested upload fields are refused');
    }finally{$_SERVER=$saved;$_POST=[];$_FILES=[];}
    // UploadedFile
    verify((new UploadedFile(__FILE__,'../../etc/pass"wd',1))->name==='passwd'&&(new UploadedFile(__FILE__,"C:\\x\\cv\x01.pdf",1))->name==='cv.pdf'&&(new UploadedFile(__FILE__,"\xff",1))->name==='upload'&&strlen((new UploadedFile(__FILE__,str_repeat('ä',150),1))->name)===200,'Client file names lose directories, controls, quotes and invalid UTF-8');
    $fake=upload($root,'<?php echo 1;','cv.pdf');
    verify($file->mediaType()==='application/pdf'&&$fake->mediaType()!=='application/pdf'&&$file->sha256()===hash('sha256',PDF),'The media type comes from the content, not the name or client type');
    // FormGuard
    foreach([['cv'=>[]],['cv'=>['max_bytes'=>0,'types'=>['application/pdf']]],['cv'=>['max_bytes'=>10,'types'=>[]]],['cv'=>['max_bytes'=>10,'types'=>['PDF']]],['cv'=>['max_bytes'=>10,'types'=>['a/b'],'max_count'=>21]],['cv'=>['max_bytes'=>10,'types'=>['a/b'],'extra'=>1]],['name'=>['max_bytes'=>10,'types'=>['a/b']]],['website'=>['max_bytes'=>10,'types'=>['a/b']]],['csrf'=>['max_bytes'=>10,'types'=>['a/b']]]] as $bad)
        verify(invalid(fn()=>guard($root,['files'=>$bad])),'Invalid file rule is refused: '.json_encode($bad));
    $guard=guard($root);$token=token($guard);
    $form=submit($guard,multipart(['csrf'=>$token,'name'=>'Ada'],[]));
    verify($form->reason==='file'&&$form->status===422&&$form->fileErrors===['cv'=>'missing']&&$form->fields===['name'=>'Ada']&&$form->token===$token,'A required file that is missing keeps the input and token');
    $form=submit($guard,multipart(['csrf'=>$token,'name'=>'Ada'],['cv'=>[upload($root,PDF.str_repeat('x',1024))]]));
    verify($form->fileErrors===['cv'=>'size'],'A file above max_bytes is refused');
    $form=submit($guard,multipart(['csrf'=>$token,'name'=>'Ada'],['cv'=>[$fake]]));
    verify($form->fileErrors===['cv'=>'type'],'A file whose content is not an allowed type is refused');
    $form=submit($guard,multipart(['csrf'=>$token,'name'=>'Ada'],['cv'=>[upload($root,PDF),upload($root,PDF)]]));
    verify($form->fileErrors===['cv'=>'count'],'More files than max_count are refused');
    $form=submit($guard,multipart(['csrf'=>$token,'name'=>'Ada'],['other'=>[upload($root,PDF)]]));
    verify($form->reason==='rejected','An unexpected file field is rejected like an unknown field');
    $accepted=upload($root,PDF);
    $form=submit($guard,multipart(['csrf'=>$token,'name'=>'Ada'],['cv'=>[$accepted]]),fn(FormResult $form)=>$form->complete('sent'));
    verify($form->ok&&$form->files===['cv'=>[$accepted]],'Accepted files reach the handler');
    $again=submit($guard,multipart(['csrf'=>$token,'name'=>'Ada'],['cv'=>[upload($root,PDF)]]));
    verify($again->reason==='replayed','The same values and file count as a replay');
    $token=token($guard);
    $plain=submit(guard($root,['files'=>['cv'=>['max_bytes'=>1024,'types'=>['application/pdf']]]]),new Request('POST','/apply',['Content-Type'=>'application/x-www-form-urlencoded'],http_build_query(['csrf'=>$token,'name'=>'Ada']),'203.0.113.7'));
    verify($plain->ok&&$plain->files===[],'An optional file may be left out, also in a URL-encoded post');
    // UploadStore
    $store=new UploadStore($root);
    verify(expectRuntime(fn()=>$store->diagnostics()),'The store needs an explicit install');
    $store->install();$store->install();
    $now=time();
    $kept=$store->store(upload($root,PDF,'Lebenslauf Ada.pdf'),'apply','job-1',30,$now);
    verify(is_file($kept->path)&&str_starts_with(str_replace('\\','/',$kept->path),str_replace('\\','/',$root).'/storage/uploads/files/')&&$kept->name==='Lebenslauf Ada.pdf'&&$kept->mediaType==='application/pdf'&&$kept->expiresAt===$now+30*86400,'A stored upload is private and records its deletion date');
    verify($store->find($kept->id)?->sha256===hash('sha256',PDF)&&$store->find('../x')===null&&count($store->forRef('job-1'))===1,'Uploads can be found by id and reference');
    foreach([['Bad Form','job',1],['apply','a@b.example',1],['apply','job',0],['apply','job',3651]] as [$formName,$ref,$days])verify(invalid(fn()=>$store->store(upload($root,PDF),$formName,$ref,$days)),'Invalid store arguments are refused: '.$ref.'/'.$days);
    $used=$store->store(upload($root,PDF),'apply','job-2',30,$now);
    verify($store->delete($used->id)&&!is_file($used->path)&&$store->find($used->id)===null&&!$store->delete($used->id),'delete() removes a used file once');
    $second=$store->store(upload($root,PDF),'apply','job-1',30,$now);
    verify($store->erase('job-1')===2&&!is_file($kept->path)&&!is_file($second->path)&&$store->forRef('job-1')===[],'erase() removes everything for one reference');
    $old=$store->store(upload($root,PDF),'apply','job-3',1,$now-3*86400);
    $fresh=$store->store(upload($root,PDF),'apply','job-4',30,$now);
    $health=$store->health(1048576,$now);
    verify(!$health['ok']&&in_array('overdue_uploads',$health['warnings'],true)&&$health['store']['expired']===1,'Health warns when expired uploads were not pruned');
    $stray=$root.'/storage/uploads/files/'.str_repeat('a',32);file_put_contents($stray,'x');touch($stray,$now-2*86400);
    $recent=$root.'/storage/uploads/files/'.str_repeat('b',32);file_put_contents($recent,'x');
    unlink($fresh->path);
    $status=$store->diagnostics($now);
    verify($status['orphan_files']===2&&$status['missing_files']===1,'Diagnostics count stray and missing files');
    $pruned=$store->prune($now);
    verify($pruned['expired']===1&&$pruned['orphan_files']===1&&!is_file($old->path)&&!is_file($stray)&&is_file($recent)&&$store->find($fresh->id)!==null,'prune() deletes expired uploads and day-old stray files only');
    $log=new PDO('sqlite:'.$root.'/storage/uploads/uploads.sqlite');
    $reasons=$log->query('SELECT reason,COUNT(*) FROM deletions GROUP BY reason ORDER BY reason')->fetchAll(PDO::FETCH_KEY_PAIR);
    $columns=array_column($log->query('PRAGMA table_info(deletions)')->fetchAll(PDO::FETCH_ASSOC),'name');
    verify($reasons===['erased'=>2,'expired'=>1,'used'=>1]&&$columns===['id','form','reason','created_at','deleted_at'],'The deletion log keeps ids, reasons and dates without names or references');
    $log->exec('UPDATE deletions SET deleted_at='.($now-400*86400));$log=null;
    verify($store->prune($now)['log_rows']===4,'Deletion log rows expire after a year');
    $limits=$store->health(0,$now);
    verify(in_array('uploads_disabled',$limits['warnings'],true)&&$limits['store']['last_prune_at']===gmdate('c',$now),'Health reports disabled uploads and the last prune');
    foreach($results as $name)echo "PASS $name\n";
    echo "Upload tests passed.\n";
}catch(Throwable $e){fwrite(STDERR,$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");$code=1;}
finally{if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$store=$log=null;gc_collect_cycles();if(is_dir($root))removeTree($root,$source.'/storage');}
function expectRuntime(callable $build):bool{try{$build();return false;}catch(RuntimeException){return true;}}
exit($code??0);
