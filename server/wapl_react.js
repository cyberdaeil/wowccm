/* 와플게시판 이모지 공감 (서버: wapl_react.php)
   게시판 스킨의 글 줄에 data-wr-id="글번호" 가 있어야 붙는다. */
(function () {
  var API = '/wowcast/wapl_react.php';
  var EMOJIS = [
    ['pray', '🙏', '기도할게요'],
    ['heart', '❤️', '사랑해요'],
    ['like', '👍', '좋아요'],
    ['laugh', '😂', '웃겨요'],
    ['cry', '😢', '함께 울어요']
  ];
  var CSS = '.wapl-rx{display:flex;flex-wrap:wrap;gap:4px;margin-top:5px;align-items:center}'
    + '.wapl-rx button{display:inline-flex;align-items:center;gap:4px;margin:0;padding:2px 8px;min-height:26px;border:1px solid #e3e6ea;border-radius:13px;background:#fff;color:#555;font:13px/1.4 sans-serif;cursor:pointer}'
    + '.wapl-rx button.on{border-color:#f5a623;background:#fff4dc;color:#8a5a00;font-weight:700}'
    + '.wapl-rx button.add{color:#9aa0a8}'
    + '.wapl-rx button:disabled{opacity:.5;cursor:default}'
    + '.wapl-rx .pick{display:inline-flex;flex-wrap:wrap;gap:4px}'
    + '.wapl-rx .pick[hidden]{display:none}';

  function clientId() {
    var id = null;
    try { id = localStorage.getItem('waplReactId'); } catch (e) {}
    if (!/^[a-f0-9]{32}$/.test(id || '')) {
      id = '';
      for (var i = 0; i < 32; i++) id += Math.floor(Math.random() * 16).toString(16);
      try { localStorage.setItem('waplReactId', id); } catch (e) {}
    }
    return id;
  }

  function request(method, body, done) {
    var x = new XMLHttpRequest();
    x.open(method, method === 'GET' ? API + '?' + body : API);
    if (method === 'POST') {
      x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
      x.setRequestHeader('X-Wapl-React', '1');
    }
    x.onloadend = function () {
      var data = null;
      try { data = JSON.parse(x.responseText); } catch (e) {}
      done(data);
    };
    x.send(method === 'POST' ? body : null);
  }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text) n.textContent = text;
    return n;
  }

  function start() {
    var rows = document.querySelectorAll('tr.wow_memo_row[data-wr-id]');
    if (!rows.length) return;
    var cid = clientId();
    var boxes = {};

    function draw(id, state) {
      var box = boxes[id];
      box.textContent = '';
      var pick = el('span', 'pick');
      pick.hidden = true;

      function button(e, count) {
        var on = state.mine.indexOf(e[0]) >= 0;
        var b = el('button', on ? 'on' : '', count ? e[1] + ' ' + count : e[1]);
        b.type = 'button'; // 게시판의 <form> 안에 있으므로 꼭 필요하다
        b.title = e[2];
        b.setAttribute('aria-label', e[2] + (count ? ' ' + count + '명' : ''));
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        b.onclick = function () { toggle(id, e[0]); };
        return b;
      }

      EMOJIS.forEach(function (e) {
        if (state.counts[e[0]]) box.appendChild(button(e, state.counts[e[0]]));
        pick.appendChild(button(e, 0));
      });

      var add = el('button', 'add', '＋😊');
      add.type = 'button';
      add.title = '공감 남기기';
      add.setAttribute('aria-label', '공감 남기기');
      add.setAttribute('aria-expanded', 'false');
      add.onclick = function () {
        pick.hidden = !pick.hidden;
        add.setAttribute('aria-expanded', String(!pick.hidden));
      };
      box.appendChild(add);
      box.appendChild(pick);
    }

    function toggle(id, emoji) {
      var buttons = boxes[id].querySelectorAll('button');
      for (var i = 0; i < buttons.length; i++) buttons[i].disabled = true; // 두 번 눌러 바로 취소되는 것 막기
      request('POST', 'wr_id=' + id + '&emoji=' + emoji + '&cid=' + cid, function (data) {
        if (data && data.ok) return draw(id, data.item);
        for (var i = 0; i < buttons.length; i++) buttons[i].disabled = false;
        alert(data && data.error === 'too_many' ? '잠시 후에 다시 눌러 주세요.' : '공감을 남기지 못했어요. 잠시 후 다시 해 주세요.');
      });
    }

    var ids = [];
    Array.prototype.forEach.call(rows, function (row) {
      var id = parseInt(row.getAttribute('data-wr-id'), 10);
      var cell = row.querySelector('.td_subject');
      if (id > 0 && cell) ids.push({ id: id, cell: cell });
    });

    // 서버 파일이 없거나 오류면 아무것도 붙이지 않는다 (게시판은 그대로)
    request('GET', 'cid=' + cid + '&ids=' + ids.map(function (r) { return r.id; }).join(','), function (data) {
      if (!data || !data.ok) return;
      var style = el('style', '', CSS);
      document.head.appendChild(style);
      ids.forEach(function (r) {
        if (!data.items[r.id]) return;
        boxes[r.id] = r.cell.appendChild(el('div', 'wapl-rx'));
        draw(r.id, data.items[r.id]);
      });
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
