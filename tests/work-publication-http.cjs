const {spawn}=require('node:child_process');
const fs=require('node:fs');const os=require('node:os');const path=require('node:path');
const assert=require('node:assert/strict');const {DatabaseSync}=require('node:sqlite');const {execFileSync}=require('node:child_process');

const root=path.resolve(__dirname,'..'),temp=fs.mkdtempSync(path.join(os.tmpdir(),'mn190-'));
const base='http://127.0.0.1:8896';let log='',server,db;
function client(){
  let cookie='',csrf='';
  return async (url,method='GET',form=null,extra={})=>{
    if(form&&!form.has('csrf')&&csrf)form.set('csrf',csrf);
    const res=await fetch(base+url,{method,headers:{...(cookie?{cookie}:{}),...extra},body:form,redirect:'manual'});
    const set=res.headers.get('set-cookie');if(set)cookie=set.split(';')[0];
    const raw=Buffer.from(await res.arrayBuffer()),html=raw.toString();
    csrf=html.match(/name="csrf" value="([^"]+)"/)?.[1]||csrf;
    return {status:res.status,html,raw,headers:res.headers};
  };
}
const params=o=>new URLSearchParams(o);
(async()=>{
 const version=process.argv[2];let app=root;
 if(version){app=path.join(temp,'mininote-app');execFileSync('unzip',['-q',version,'-d',temp]);}
 const php=process.env.MININOTE_PHP_BINARY||'php';
 const data=path.join(temp,'data');fs.mkdirSync(data);
 const env={...process.env,MININOTE_DATA_PATH:data,MININOTE_BASE_URL:base,MININOTE_WORK_FRIENDLY_URLS:'false',MININOTE_SETUP_TOKEN:'test-only-upgrade-setup-12345678901234567'};
 const start=()=>{log='';server=spawn(php,['-d',`session.save_path=${temp}`,'-S','127.0.0.1:8896','-t',app],{env});server.stderr.on('data',x=>log+=x);};
 const ready=async()=>{for(let i=0;i<80;i++){if(log.includes('started'))return;await new Promise(r=>setTimeout(r,25));}throw Error('PHP startup failed');};
 const admin=client(),guest=client();start();await ready();
 assert.equal((await admin('/index.php?page=setup')).status,200);
 await admin('/index.php?page=setup','POST',params({action:'setup',setup_token:env.MININOTE_SETUP_TOKEN,display_name:'Admin',username:'minitest',password:'test-password-123'}));
 db=new DatabaseSync(path.join(data,'database/app.sqlite'));
 assert.equal(db.prepare('SELECT count(*) n FROM users').get().n,1);
 await admin('/index.php?page=notes');
 await admin('/index.php','POST',params({action:'save_note',id:0,title:'Fixture note',body:'Test content'}));
 const note=db.prepare('SELECT id FROM notes').get().id;
 if(version){
    assert.equal(+db.prepare("SELECT meta_value FROM app_meta WHERE meta_key='schema_version'").get().meta_value,JSON.parse(fs.readFileSync(path.join(app,"update-manifest.json"),"utf8")).schema_version);
    if(db.prepare("SELECT name FROM sqlite_master WHERE name='note_html_documents'").get())
      db.prepare('INSERT INTO note_html_documents(note_id,filename,markup,updated_at) VALUES(?,?,?,?)').run(note,'prior.html','<html><body><p>Pre-upgrade HTML fixture</p></body></html>','2026-01-01');
    const update=new FormData();update.set('action','install_update_zip');update.set('update_zip',new Blob([fs.readFileSync(process.argv[3])]),'mininote-update.zip');
    const before=fs.readFileSync(path.join(app,'config.php'));
    const res=await admin('/index.php','POST',update);
    assert.equal(res.status,302);
    assert.equal(fs.readFileSync(path.join(app,'VERSION'),'utf8').trim(),fs.readFileSync(path.join(root,'VERSION'),'utf8').trim());
    assert.deepEqual(fs.readFileSync(path.join(app,'config.php')),before);
    await admin('/index.php?page=dashboard');
    assert.equal(+db.prepare("SELECT meta_value FROM app_meta WHERE meta_key='schema_version'").get().meta_value,193);
    assert.equal(db.prepare('SELECT title FROM notes WHERE id=?').get(note).title,'Fixture note');
    if(db.prepare('SELECT filename FROM note_html_documents WHERE note_id=?').get(note)?.filename==='prior.html'){
      const migrated=await admin('/index.php?page=note&id='+note);
      assert(migrated.html.includes('Pre-upgrade HTML fixture'));assert(!migrated.html.includes('prior.html'));
      db.prepare('DELETE FROM note_html_documents WHERE note_id=?').run(note);
    }
    assert(fs.readdirSync(path.join(data,'backups')).some(x=>x.startsWith('mininote-backup-')));
 }
 const uploadHtml=(fields,name,data)=>{
  const form=new FormData();for(const [k,v] of Object.entries(fields))form.set(k,v);
  form.set('note_html',new Blob([data]),name);return form;
 };
 const content='<!doctype html><html dir="rtl"><meta charset="UTF-8"><style>.card{background:#09a}</style><main><h1>صفحهٔ نمونه</h1><p class="card">HTML fixture</p></main></html>';
 const draft=await admin('/note-html.php','POST',uploadHtml({id:0},'sample.html',content));
 assert.equal(draft.status,200,draft.html);assert(draft.html.includes('HTML fixture'));assert.match(draft.headers.get('content-security-policy'),/^sandbox;/);
 assert.equal(db.prepare('SELECT count(*) n FROM note_html_documents').get().n,0);
 const portable=path.join(temp,'portable.zip');
 execFileSync('python3',['-c',`import zipfile,sys,base64
with zipfile.ZipFile(sys.argv[1],'w',zipfile.ZIP_DEFLATED) as z:
 z.writestr('page/index.html','<!doctype html><html dir="rtl"><head><link rel="stylesheet" href="css/theme.css"></head><body><h1>صفحه آزمایشی</h1><img src="assets/photo.png" alt="عکس"><p>HTML portable fixture</p></body></html>')
 z.writestr('page/css/theme.css','@import "layout.css"; img {max-width:100%;background:url(../assets/photo.png)}')
 z.writestr('page/css/layout.css','h1 {color:#093;}')
 z.writestr('page/assets/photo.png',base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII='))
`,portable]);
 const saved=await admin('/index.php?page=note&id='+note,'POST',uploadHtml({action:'save_note',id:note,title:'Fixture note',body:'Test content',note_html_mode:'original'},'portable.zip',fs.readFileSync(portable)));
 assert.equal(saved.status,302);
 const ownDoc=await admin('/note-html.php?id='+note);
 assert.equal(ownDoc.status,200);assert(ownDoc.html.includes('data:image/png;base64,'));assert(ownDoc.html.includes('color:#093'));const editorPage=(await admin('/index.php?page=note&id='+note)).html;assert(editorPage.includes('shadowrootmode'));assert(!editorPage.includes('portable.zip'));
 assert.equal((await guest('/note-html.php?id='+note)).status,404);
 await admin('/index.php?page=note&id='+note,'POST',uploadHtml({action:'save_note',id:note,title:'Fixture note',body:'Test content',note_html_mode:'editable'},'sample.html',content));
 assert(db.prepare('SELECT body FROM notes WHERE id=?').get(note).body.includes('<h2>صفحهٔ نمونه</h2>'));
 assert(db.prepare('SELECT markup FROM note_html_documents WHERE note_id=?').get(note).markup.includes('HTML portable fixture'));
 const destPost=(action,fields)=>admin('/index.php','POST',params({action,...fields}));
 await destPost('save_note',{title:'Dedicated destination note',body:'Destination body',editor_placement:1,editor_status:'public',editor_show_section:1,editor_show_front:1});
 const placed=db.prepare("SELECT p.* FROM work_publications p WHERE p.title='Dedicated destination note'").get();
 assert(placed&&placed.show_section&&placed.show_front&&!placed.show_home);
 assert((await guest('/index.php?page=public-notes')).html.includes('Dedicated destination note'));
 assert((await guest('/index.php?page=home')).html.includes('Dedicated destination note'));
 assert(!(await guest('/index.php?page=work-view')).html.includes('Dedicated destination note'));
 await destPost('save_note',{id:placed.entity_id,title:'Dedicated destination note',body:'Destination body',editor_placement:1,editor_status:'password',editor_password:'secure-test-password',editor_show_section:1,editor_show_front:1});
 assert(!(await guest('/index.php?page=public-notes')).html.includes('Dedicated destination note'));
 assert(!(await guest('/index.php?page=home')).html.includes('Dedicated destination note'));
 await admin('/work-action.php','POST',params({op:'save',source:'direct',kind:'video',title:'Placement video fixture',locator:'https://example.test/clip.mp4',attach_note:placed.entity_id,editor_placement:1,editor_status:'public',editor_show_section:1,editor_show_home:1}));
 const placedVideo=db.prepare("SELECT id FROM work_media WHERE title='Placement video fixture'").get().id;
 assert(db.prepare('SELECT note_id FROM work_notes WHERE media_id=?').get(placedVideo).note_id===placed.entity_id);
 assert((await guest('/index.php?page=public-files')).html.includes('Placement video fixture'));
 assert((await guest('/index.php?page=work-view')).html.includes('Placement video fixture'));
 assert(!(await guest('/index.php?page=public-notes')).html.includes('Placement video fixture'));
 db.prepare('DELETE FROM work_publications WHERE entity_id=? AND kind=?').run(placedVideo,'media');
 db.prepare('DELETE FROM work_publications WHERE entity_id=? AND kind=?').run(placed.entity_id,'note');
 db.prepare('DELETE FROM work_media WHERE id=?').run(placedVideo);
 const dataOwner=db.prepare('SELECT id FROM users').get().id;
 const initial=db.prepare("INSERT INTO notes(user_id,title,body,created_at,updated_at) VALUES(?,?,'Text','2000-01-01',?)");
 const old=Number(initial.run(dataOwner,'Public item older than private rows','2000-01-01').lastInsertRowid);
 db.prepare("INSERT INTO public_listings(user_id,entity_type,entity_id,public_slug,is_public,show_on_home,created_at,updated_at) VALUES(?,'note',?,'older-item',1,1,'2000-01-01','2000-01-01')").run(dataOwner,old);
 db.exec('BEGIN');for(let i=0;i<3001;i++)initial.run(dataOwner,'Private fixture '+i,'2026-01-01');db.exec('COMMIT');
 let list=await guest('/index.php?page=public-notes');assert.equal(list.status,200);assert(list.html.includes('Public item older than private rows'));assert(!list.html.includes('Private fixture'));
 await admin('/index.php?page=note&id='+old);
 await admin('/index.php','POST',params({action:'public_listing_save',entity_type:'note',entity_id:old,public_slug:'older-item',publish_mode:'private'}));
 db.prepare("INSERT INTO public_section_settings(user_id,entity_type,publish_mode,created_at,updated_at) VALUES(?,'note','all','2000-01-01','2000-01-01')").run(dataOwner);
 assert.equal((await guest('/index.php?page=public-item&type=note&slug=older-item')).status,404);
 list=await guest('/index.php?page=public-notes');assert(!list.html.includes('Public item older than private rows'));
 db.prepare('DELETE FROM notes WHERE id<>?').run(note);
 db.exec('DELETE FROM public_section_settings');
 await admin('/index.php?page=note&id='+note);
 const compose=await admin('/index.php?page=compose');
 assert.equal(compose.status,200);assert(compose.html.includes('kind=video')&&compose.html.includes('kind=audio'));
 const editor=await admin('/index.php?page=note&id='+note);
 assert(editor.html.includes('form="studio-note"')&&editor.html.includes('name="body"')&&editor.html.includes('data-editor-mode="source"'));
 await admin('/index.php','POST',params({action:'save_link',title:'Trash test link',url:'https://example.test/restore-link',link_type:'website'}));
 const link=db.prepare('SELECT id FROM links WHERE title=?').get('Trash test link').id;
 await admin('/work-action.php','POST',params({op:'list-trash',kind:'link','ids[]':link}));
 const linkTrash=db.prepare("SELECT id FROM trash_bin WHERE entity_type='link' AND entity_id=?").get(link);
 const trashPage=await admin('/index.php?page=links&view=trash');
 assert.equal(trashPage.status,200);assert(trashPage.html.includes('Trash test link')&&trashPage.html.includes('name="return_to" value="link-trash"'));
 const restoredLink=await admin('/index.php','POST',params({action:'restore_trash',trash_id:linkTrash.id,return_to:'link-trash'}));
 assert.equal(restoredLink.headers.get('location'),'index.php?page=links&view=trash');
 assert(db.prepare('SELECT id FROM links WHERE id=?').get(link));
 const wa=(o)=>admin('/work-action.php','POST',params(o));
 assert.equal((await admin('/index.php?page=media-library')).status,200);
 const form=new FormData();for(const [k,v] of Object.entries({op:'save',source:'upload',kind:'audio',title:'Fixture audio'}))form.set(k,v);
 // A valid 8 kHz 16-bit mono PCM WAVE, 800 samples.
 const wav=Buffer.alloc(1644);wav.write('RIFF');wav.writeUInt32LE(1636,4);wav.write('WAVEfmt ',8);wav.writeUInt32LE(16,16);wav.writeUInt16LE(1,20);wav.writeUInt16LE(1,22);wav.writeUInt32LE(8000,24);wav.writeUInt32LE(16000,28);wav.writeUInt16LE(2,32);wav.writeUInt16LE(16,34);wav.write('data',36);wav.writeUInt32LE(1600,40);
 const vtt='WEBVTT\n\n00:00:00.000 --> 00:00:00.100\nFixture caption';form.set('captions_vtt',vtt);
 form.set('media_file',new Blob([wav]),'test.wav');
 await admin('/work-action.php','POST',form);
 const media=db.prepare('SELECT * FROM work_media').get();assert.equal(media.title,'Fixture audio');
 const id=media.id;
 await wa({op:'attach',kind:'note',note,media_id:id});
 assert.equal(db.prepare('SELECT count(*) n FROM work_notes').get().n,1);
 const publish=(slug,status,opts={})=>wa({op:'publish',kind:'note',id:note,title:'Published fixture',slug,status,...opts});
 const page=slug=>'/index.php?page=work-view&work_slug='+slug;
 await publish('first-fixture','password',{password:'test-public-pass'});
 const publication=db.prepare('SELECT id FROM work_publications').get().id,stream='/work-file.php?id='+id+'&publication='+publication,doc='/note-html.php?id='+note+'&publication='+publication;
 assert.equal((await guest(stream)).status,404);
 assert.equal((await guest(doc)).status,404);
 assert.equal((await guest(stream+'&captions=1')).status,404);
 assert(!((await guest(page('first-fixture'))).html.includes('Test content')));
 assert.equal((await guest('/index.php?page=public-item&type=note&slug=note-'+note)).status,404);
 await guest('/work-action.php','POST',params({unlock:publication,password:'test-public-pass'}));
 const passwordPage=await guest(page('first-fixture'));assert(passwordPage.html.includes('Test content'));assert(passwordPage.html.includes('HTML portable fixture'));assert(!passwordPage.html.includes('portable.zip'));assert(!passwordPage.html.includes('<iframe'));
 assert((await guest(doc)).html.includes('HTML portable fixture'));
 const captions=await guest(stream+'&captions=1');assert.equal(captions.status,200);assert.match(captions.headers.get('content-type'),/^text\/vtt/);assert.equal(captions.html.replace(/\r\n/g,'\n'),vtt);
 const part=await guest(stream,'GET',null,{Range:'bytes=0-43'});assert.equal(part.status,206);assert.deepEqual(part.raw,wav.subarray(0,44));
 assert.equal((await guest(stream,'HEAD')).raw.length,0);
 assert.equal((await guest(stream,'GET',null,{Range:'bytes=5000-'})).status,416);
 assert.equal((await guest(stream+'&download=1')).status,404);
 await publish('second-fixture','public',{show_home:1});
 assert.equal((await guest(page('first-fixture'))).status,302);assert((await guest('/index.php?page=work-route&work_slug=second-fixture')).html.includes('Test content'));
 assert((await guest('/index.php?page=work-view')).html.includes('Published fixture'));
 await publish('second-fixture','private');
 assert.equal((await guest(page('first-fixture'))).status,404);
 assert.equal((await guest(stream)).status,404);
 assert.equal((await guest(doc)).status,404);
 assert.equal((await guest(stream+'&captions=1')).status,404);
 await wa({op:'list-trash',kind:'note','ids[]':note});
 assert.equal(db.prepare('SELECT count(*) n FROM notes').get().n,0);
 const trash=db.prepare('SELECT id FROM trash_bin').get().id;
 await admin('/index.php','POST',params({action:'restore_trash',trash_id:trash}));
 assert.equal(db.prepare('SELECT count(*) n FROM work_notes').get().n,1);
 assert.equal(db.prepare('PRAGMA foreign_key_check').all().length,0);
 await wa({op:'save',source:'provider',kind:'video',title:'Platform',locator:'https://youtu.be/dQw4w9WgXcQ'});
 assert(db.prepare("SELECT 1 FROM work_media WHERE source='youtube'").get());
 await wa({op:'save',source:'direct',kind:'video',title:'Direct',locator:'https://example.test/clips/cut.mp4'});
 assert(db.prepare("SELECT 1 FROM work_media WHERE source='direct'").get());
 await wa({op:'save',source:'auto',kind:'video',title:'Detected audio',locator:'https://example.test/sample.mp3?v=1'});
 assert.deepEqual({...db.prepare("SELECT kind,source FROM work_media WHERE title='Detected audio'").get()},{kind:'audio',source:'direct'});
 const mediaEditor=await admin('/index.php?page=media-library&id='+id);
 assert(mediaEditor.html.includes('id="studio-media"')&&mediaEditor.html.includes('ذخیره و انتشار'));
 assert((await admin('/note-html.php?id='+note)).html.includes('HTML portable fixture'));
 await admin('/index.php?page=note&id='+note,'POST',params({action:'save_note',id:note,title:'Fixture note',body:'Test content',note_html_remove:1}));
 assert.equal((await admin('/note-html.php?id='+note)).status,404);
 console.log('MiniNote publication HTTP passed: upload/Range, password, aliases, legacy route denial, private revocation, provider/direct, bulk trash/restore and HTML/ZIP import, inline rendering and publication destinations'+(version?', signed upgrade':''));
})().catch(e=>{console.error(e);console.error(log.slice(-3500));process.exitCode=1;}).finally(()=>{db?.close();server?.kill();fs.rmSync(temp,{recursive:true,force:true});});
