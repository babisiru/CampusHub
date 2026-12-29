import {a as api} from './ui-B9B2iJ8w.js';
const host=document.getElementById('club-list');
try {
  const {items}=await api.get('/api/public/clubs');
  if(!items.length) {host.textContent='No active clubs yet.';}
  else {
    host.className='club-marquee';
    const track=document.createElement('div'); track.className='club-track';
    const group=document.createElement('div'); group.className='club-group';
    for(const club of items) {
      const card=document.createElement('article'); card.className='announce-card club-slide';
      if(club.cover_url){const img=document.createElement('img');img.src=club.cover_url;img.alt='';card.append(img);}
      const title=document.createElement('h3');title.textContent=club.name;card.append(title);
      const meta=document.createElement('p');meta.textContent=club.department_name||'University-wide';card.append(meta);
      group.append(card);
    }
    const copy=group.cloneNode(true);copy.setAttribute('aria-hidden','true');
    track.append(group,copy);host.replaceChildren(track);
  }
}catch(e){host.textContent='Clubs could not be loaded.';}
