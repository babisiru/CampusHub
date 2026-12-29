import {a as api} from '../ui-B9B2iJ8w.js';
export function openNewHodClub(onCreated) {
  const dialog=document.createElement('dialog');
  dialog.className='academic-editor';
  dialog.innerHTML='<h2>Create a club</h2><p>Introduce your department club to students.</p><form><fieldset><legend>Club details</legend><label>Club name<input name="name" minlength="3" maxlength="120" placeholder="e.g. Software Developers Club" required></label><label>Description<textarea name="description" maxlength="2000" placeholder="Describe the club’s purpose and activities"></textarea></label></fieldset><fieldset><legend>Cover image</legend><label class="file-zone">Choose a PNG or JPEG image, up to 7 MB<input name="image" type="file" accept="image/png,image/jpeg" required></label><img class="cover-preview" alt="Selected cover preview" hidden></fieldset><p role="status"></p><div class="editor-actions"><button class="btn btn-secondary cancel" type="button">Cancel</button><button class="btn" type="submit">Create club</button></div></form>';
  document.body.append(dialog); dialog.showModal();
  dialog.onclose=()=>dialog.remove();
  dialog.querySelector('.cancel').onclick=()=>dialog.close();
  const form=dialog.querySelector('form'), status=form.querySelector('[role=status]');
  let previewUrl;
  form.elements.image.onchange=()=>{
    if(previewUrl) URL.revokeObjectURL(previewUrl);
    const file=form.elements.image.files[0], img=dialog.querySelector('.cover-preview');
    img.hidden=!file;
    if(file){previewUrl=URL.createObjectURL(file);img.src=previewUrl;}
  };
  dialog.addEventListener('close',()=>{if(previewUrl)URL.revokeObjectURL(previewUrl);});
  form.onsubmit=async e=>{
    e.preventDefault();
    const button=form.querySelector('[type=submit]'), data=new FormData(form);
    if(data.get('image').size>7340032){status.textContent='Image must be 7 MB or smaller.';return;}
    button.disabled=true;
    try {await api.post('/api/clubs',data); dialog.close(); onCreated();}
    catch(err){status.textContent=err.message;} finally{button.disabled=false;}
  };
}
