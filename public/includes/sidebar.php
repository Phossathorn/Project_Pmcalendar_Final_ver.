<?php

declare(strict_types=1);

$sidebarCurrentNav = (string) ($sidebarCurrentNav ?? '');
$sidebarAccountName = (string) ($sidebarAccountName ?? ($accountName ?? $displayName ?? $username ?? 'User'));
$sidebarAccountPhoto = trim((string) ($sidebarAccountPhoto ?? ($accountPhoto ?? $avatarUrl ?? '')));
$sidebarAccountRole = (string) ($sidebarAccountRole ?? ($accountRole ?? ''));
$sidebarAccountInitial = (string) ($sidebarAccountInitial ?? ($accountInitial ?? $initial ?? 'U'));
$sidebarCancelRequestCount = isset($sidebarCancelRequestCount) ? (int) $sidebarCancelRequestCount : null;

$navClass = static function (string $navKey) use ($sidebarCurrentNav): string {
    return $sidebarCurrentNav === $navKey ? ' active' : '';
};
?>
<aside class="sidebar">
    <div class="sidebar-brand">
        <span class="brand-badge">PM</span>
        <strong>PM Operations</strong>
    </div>
    <div class="sidebar-divider"></div>

    <nav class="sidebar-nav">
        <a class="sub-link<?= $navClass('dashboard') ?>" href="dashboard.php">DASHBOARD</a>
        <a class="sub-link<?= $navClass('calenda') ?>" href="calenda.php">PM TEAM MACHINE</a>
        <a class="sub-link<?= $navClass('pm_calendar') ?>" href="pm_calendar.php">PM CALENDAR</a>
        <a class="sub-link<?= $navClass('pm_record') ?>" href="pm_record.php">PM RECORD</a>
        <?php if ($sidebarAccountRole === 'admin'): ?>
            <a class="sub-link<?= $navClass('activity_log') ?>" href="activity_log.php">ACTIVITY LOG</a>
            <a class="sub-link<?= $navClass('cancel_requests') ?>" href="cancel_requests.php">CANCEL WORK<?= $sidebarCancelRequestCount !== null && $sidebarCancelRequestCount > 0 ? ' (' . $sidebarCancelRequestCount . ')' : '' ?></a>
            <a class="sub-link<?= $navClass('user_management') ?>" href="user_management.php">USER MANAGEMENT</a>
        <?php endif; ?>
    </nav>

    <div class="sidebar-divider"></div>
    <div class="account-card">
        <div class="account-avatar<?= $sidebarAccountPhoto !== '' ? ' has-image' : '' ?>">
            <?php if ($sidebarAccountPhoto !== ''): ?>
                <img src="<?= h($sidebarAccountPhoto) ?>" alt="รูปโปรไฟล์">
            <?php else: ?>
                <?= h($sidebarAccountInitial) ?>
            <?php endif; ?>
        </div>
        <div class="account-meta">
            <strong><?= h($sidebarAccountName) ?></strong>
            <span><?= h($sidebarAccountRole !== '' ? $sidebarAccountRole : 'บัญชีผู้ใช้งาน') ?></span>
        </div>
        <details class="account-menu">
            <summary aria-label="เมนูบัญชี">...</summary>
            <div class="account-dropdown">
                <a href="account.php">จัดการบัญชี</a>
                <a class="danger" href="index.php?logout=1">ออกจากระบบ</a>
            </div>
        </details>
    </div>
</aside>

<button type="button" class="chat-fab" id="chatFab" aria-label="Open chat">Chat</button>
<section class="chat-panel" id="chatPanel" hidden>
    <header class="chat-panel-head">
        <div style="display:flex;align-items:center;gap:8px;">
            <button type="button" class="chat-back" id="chatBack" hidden aria-label="Back to chat list">&lt;</button>
            <strong id="chatTitle">Chats</strong>
        </div>
        <button type="button" class="chat-close" id="chatClose" aria-label="Close chat">x</button>
    </header>
    <div class="chat-room-list" id="chatRoomList" hidden></div>
    <div class="chat-panel-body" id="chatBody" hidden></div>
    <form class="chat-panel-form" id="chatForm" hidden>
        <input type="text" id="chatInput" maxlength="1000" placeholder="Type a message..." required>
        <button type="submit">Send</button>
    </form>
</section>

<style>
.chat-fab{position:fixed;right:24px;bottom:24px;z-index:1200;border:0;border-radius:999px;padding:12px 16px;background:#b91c1c;color:#fff;font-weight:700;box-shadow:0 10px 24px rgba(17,24,39,.28);cursor:pointer}
.chat-panel{position:fixed;right:24px;bottom:84px;z-index:1201;width:min(360px,calc(100vw - 24px));height:480px;max-height:70vh;background:#fff;border:1px solid #d1d5db;border-radius:14px;display:grid;grid-template-rows:auto 1fr auto;box-shadow:0 16px 32px rgba(17,24,39,.26)}
.chat-panel[hidden]{display:none !important}
.chat-panel-head{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border-bottom:1px solid #e5e7eb}
.chat-close{border:1px solid #d1d5db;background:#fff;border-radius:8px;padding:2px 8px;cursor:pointer}
.chat-back{border:1px solid #d1d5db;background:#fff;border-radius:8px;padding:2px 8px;cursor:pointer}
.chat-room-list{display:grid;gap:4px;padding:8px;border-bottom:1px solid #e5e7eb;max-height:120px;overflow:auto;background:#fff}
.chat-room-list[hidden]{display:none !important}
.chat-room-item{border:1px solid #e5e7eb;background:#f8fafc;border-radius:8px;padding:6px 8px;cursor:pointer;font-size:12px;text-align:left}
.chat-room-item.active{border-color:#b91c1c;background:#fee2e2}
.chat-room-item small{display:block;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.chat-panel-body{padding:10px;overflow:auto;background:#f8fafc;display:grid;gap:8px}
.chat-panel-body[hidden]{display:none !important}
.chat-msg{display:flex;flex-direction:column;gap:3px;align-items:flex-start}
.chat-msg.me{align-items:flex-end}
.chat-row{display:flex;align-items:flex-end;gap:6px;max-width:100%}
.chat-msg.me .chat-row{justify-content:flex-end}
.chat-time{font-size:11px;color:#94a3b8;line-height:1;white-space:nowrap;transform:translateY(-2px)}
.chat-day{font-size:11px;color:#64748b;text-align:center;margin:4px 0 2px}
.chat-bubble{display:inline-block;width:auto;max-width:82%;background:#fff;border:1px solid #d1d5db;border-radius:12px;padding:7px 9px;line-height:1.4;white-space:pre-wrap;word-break:break-word}
.chat-msg.me .chat-bubble{background:#fee2e2;border-color:#fecaca}
.chat-panel-form{display:grid;grid-template-columns:1fr auto;gap:8px;padding:10px;border-top:1px solid #e5e7eb}
.chat-panel-form[hidden]{display:none !important}
.chat-panel-form input{border:1px solid #cbd5e1;border-radius:10px;padding:8px 10px}
.chat-panel-form button{border:1px solid #991b1b;background:#b91c1c;color:#fff;border-radius:10px;padding:8px 12px;cursor:pointer}
.chat-fab.has-unread::after{content:attr(data-unread);position:absolute;top:-6px;right:-6px;min-width:18px;height:18px;border-radius:999px;background:#111827;color:#fff;font-size:11px;display:grid;place-items:center;padding:0 4px}
</style>

<script>
(function(){
    var fab=document.getElementById('chatFab');
    var panel=document.getElementById('chatPanel');
    var closeBtn=document.getElementById('chatClose');
    var backBtn=document.getElementById('chatBack');
    var titleEl=document.getElementById('chatTitle');
    var roomList=document.getElementById('chatRoomList');
    var body=document.getElementById('chatBody');
    var form=document.getElementById('chatForm');
    var input=document.getElementById('chatInput');
    if(!fab||!panel||!body||!form||!input||!titleEl||!roomList||!backBtn){return;}

    var lastId=0;
    var me='';
    var isAdmin=false;
    var currentRoom='';
    var unread=0;
    var open=false;
    var view='list';

    function esc(s){
        return String(s).replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]);});
    }
    function dt(s){
        if(!s){return '-';}
        var d=new Date(String(s).replace(' ','T'));
        if(isNaN(d.getTime())){return s;}
        return d.toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
    }
    function dayKey(s){
        var d=new Date(String(s).replace(' ','T'));
        if(isNaN(d.getTime())){return '';}
        var y=d.getFullYear();
        var m=String(d.getMonth()+1).padStart(2,'0');
        var day=String(d.getDate()).padStart(2,'0');
        return y+'-'+m+'-'+day;
    }
    function dayLabel(s){
        var d=new Date(String(s).replace(' ','T'));
        if(isNaN(d.getTime())){return s||'-';}
        return d.toLocaleString([], {year:'numeric', month:'short', day:'2-digit', hour:'2-digit', minute:'2-digit'});
    }
    function ts(s){
        var d=new Date(String(s).replace(' ','T'));
        return isNaN(d.getTime()) ? 0 : d.getTime();
    }
    function setUnread(n){
        unread=n;
        if(unread>0){
            fab.classList.add('has-unread');
            fab.setAttribute('data-unread',unread>99?'99+':String(unread));
        }else{
            fab.classList.remove('has-unread');
            fab.removeAttribute('data-unread');
        }
    }
    var lastDayShown='';
    function appendMsg(m){
        var mine = me!=='' && m.sender_username===me;
        var dKey = dayKey(m.created_at);
        if(dKey!=='' && dKey!==lastDayShown){
            var dayDiv=document.createElement('div');
            dayDiv.className='chat-day';
            dayDiv.textContent=dayLabel(m.created_at);
            body.appendChild(dayDiv);
            lastDayShown=dKey;
        }
        var wrap=document.createElement('article');
        wrap.className='chat-msg'+(mine?' me':'');
        wrap.innerHTML='<div class="chat-row">'
            +'<span class="chat-time">'+esc(dt(m.created_at))+'</span>'
            +'<div class="chat-bubble">'+esc(m.message_text||'')+'</div>'
            +'</div>';
        body.appendChild(wrap);
    }
    function openListView(){
        view='list';
        titleEl.textContent='Chats';
        backBtn.hidden=true;
        roomList.hidden=false;
        body.hidden=true;
        form.hidden=true;
        roomList.style.display='grid';
        body.style.display='none';
        form.style.display='none';
    }

    function openChatView(){
        view='chat';
        titleEl.textContent=isAdmin ? 'Chat Room' : 'Admin Chat';
        backBtn.hidden=!isAdmin;
        roomList.hidden=true;
        body.hidden=false;
        form.hidden=false;
        roomList.style.display='none';
        body.style.display='grid';
        form.style.display='grid';
        setTimeout(function(){ body.scrollTop=body.scrollHeight; input.focus(); },0);
    }

    function renderRoomList(rooms){
        roomList.innerHTML='';
        if(!isAdmin){
            roomList.hidden=true;
            return;
        }
        roomList.hidden=false;
        if(!Array.isArray(rooms) || rooms.length===0){
            var empty=document.createElement('div');
            empty.className='chat-room-item';
            empty.textContent='No chat yet';
            roomList.appendChild(empty);
            return;
        }
        rooms.forEach(function(r){
            var btn=document.createElement('button');
            btn.type='button';
            btn.className='chat-room-item'+(r.room_key===currentRoom?' active':'');
            btn.innerHTML='<strong>'+esc(r.title||r.room_key||'User')+'</strong><small>'+esc((r.last_message||'').slice(0,60))+'</small>';
            btn.addEventListener('click', function(){
                if(currentRoom===r.room_key && view==='chat'){return;}
                currentRoom=r.room_key;
                lastId=0;
                lastDayShown='';
                body.innerHTML='';
                renderRoomList(rooms);
                openChatView();
                load();
            });
            roomList.appendChild(btn);
        });
    }

    async function loadRooms(){
        try{
            var res=await fetch('chat_widget.php?action=rooms',{credentials:'same-origin'});
            if(!res.ok){return;}
            var data=await res.json();
            if(!data||!data.ok){return;}
            me = data.me || me;
            isAdmin = !!data.is_admin;
            if(currentRoom===''){
                currentRoom = data.active_room || ('user:'+me);
            }
            titleEl.textContent = isAdmin ? 'Chats' : 'Admin Chat';
            renderRoomList(data.rooms||[]);
        }catch(_e){}
    }

    async function load(){
        try{
            if(currentRoom===''){ return; }
            var res=await fetch('chat_widget.php?action=messages&room_key='+encodeURIComponent(currentRoom)+'&since_id='+encodeURIComponent(lastId),{credentials:'same-origin'});
            if(!res.ok){return;}
            var data=await res.json();
            if(!data||!data.ok){return;}
            me=data.me||me;
            isAdmin=!!data.is_admin;
            var msgs=data.messages||[];
            if(msgs.length===0){return;}
            msgs.forEach(function(m){
                appendMsg(m);
                lastId=Math.max(lastId,Number(m.message_id||0));
                if(!open && me!=='' && m.sender_username!==me){ unread++; }
            });
            if(open){
                setUnread(0);
                body.scrollTop=body.scrollHeight;
            }else{
                setUnread(unread);
            }
        }catch(_e){}
    }
    async function send(text){
        var fd=new FormData();
        fd.append('action','send');
        fd.append('room_key',currentRoom);
        fd.append('text',text);
        var res=await fetch('chat_widget.php',{method:'POST',body:fd,credentials:'same-origin'});
        if(!res.ok){throw new Error('send failed');}
    }
    fab.addEventListener('click',function(){
        open=true;
        panel.hidden=false;
        setUnread(0);
        if(isAdmin){
            openListView();
            loadRooms();
        }else{
            openChatView();
            body.scrollTop=body.scrollHeight;
            input.focus();
        }
    });
    backBtn.addEventListener('click', async function(e){
        e.preventDefault();
        e.stopPropagation();
        currentRoom='';
        lastId=0;
        lastDayShown='';
        body.innerHTML='';
        openListView();
        await loadRooms();
    });
    closeBtn.addEventListener('click',function(){
        open=false;
        panel.hidden=true;
    });
    form.addEventListener('submit',async function(e){
        e.preventDefault();
        if(currentRoom===''){ return; }
        var t=input.value.trim();
        if(!t){return;}
        input.value='';
        try{
            await send(t);
            await load();
            body.scrollTop=body.scrollHeight;
        }catch(_e){}
    });

    (async function init(){
        await loadRooms();
        if(isAdmin){
            openListView();
        }else{
            openChatView();
            await load();
        }
    })();

    setInterval(async function(){
        await loadRooms();
        if(!isAdmin || (open && view==='chat')){ await load(); }
    },3000);
})();
</script>


