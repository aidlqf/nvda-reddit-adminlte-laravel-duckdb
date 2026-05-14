<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>NVDA Reddit Analytics · Laravel + DuckDB</title>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.2/css/all.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
  <style>
    :root { --nvda-green: #76b900; }
    body { background: #f4f6f9; }
    .brand-link .brand-text { font-weight: 700; letter-spacing: .2px; }
    .content-wrapper { min-height: 100vh; }
    .small-box .icon { top: 8px; }
    .card-title { font-weight: 700; }
    .chip { display:inline-block; padding:.25rem .5rem; border-radius:999px; background:#eef2f7; font-size:.78rem; margin:.12rem; }
    .term-chip { background:#eaf7df; color:#285400; }
    .table td, .table th { vertical-align: middle; }
    .title-cell { max-width: 520px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .text-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
    .sentiment-pos { color: #1f8b24; font-weight: 700; }
    .sentiment-neg { color: #c62828; font-weight: 700; }
    .sentiment-neu { color: #666; font-weight: 700; }
    .main-sidebar { background: #101820; }
    .brand-link { border-bottom-color: rgba(255,255,255,.08); }
    .nav-sidebar .nav-link.active { background: var(--nvda-green); color: #fff; }
    .btn-nvda { background: var(--nvda-green); border-color: var(--nvda-green); color: #fff; }
    .btn-nvda:hover { color:#fff; filter: brightness(.95); }
    .overlay-dark { position:absolute; inset:0; background:rgba(255,255,255,.72); z-index:10; display:none; align-items:center; justify-content:center; }
    .card.loading .overlay-dark { display:flex; }
    .timeline-note { font-size:.9rem; color:#666; }
  </style>
</head>
<body class="hold-transition sidebar-mini layout-fixed">
<div class="wrapper">
  <nav class="main-header navbar navbar-expand navbar-white navbar-light">
    <ul class="navbar-nav">
      <li class="nav-item"><a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a></li>
      <li class="nav-item d-none d-sm-inline-block"><a href="/" class="nav-link">Dashboard</a></li>
    </ul>
    <ul class="navbar-nav ml-auto">
      <li class="nav-item mr-2"><span class="nav-link text-mono" id="lastRefresh">No refresh yet</span></li>
      <li class="nav-item"><button id="refreshBtn" class="btn btn-sm btn-nvda"><i class="fas fa-sync-alt mr-1"></i> Refresh Reddit Data</button></li>
    </ul>
  </nav>

  <aside class="main-sidebar sidebar-dark-primary elevation-4">
    <a href="/" class="brand-link">
      <span class="brand-text font-weight-light ml-2">NVDA Reddit Lab</span>
    </a>
    <div class="sidebar">
      <nav class="mt-3">
        <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu">
          <li class="nav-item"><a href="#overview" class="nav-link active"><i class="nav-icon fas fa-chart-line"></i><p>Last 7 Days</p></a></li>
          <li class="nav-item"><a href="#subreddits" class="nav-link"><i class="nav-icon fab fa-reddit"></i><p>Subreddits</p></a></li>
          <li class="nav-item"><a href="#posts" class="nav-link"><i class="nav-icon fas fa-comments"></i><p>Top Discussions</p></a></li>
          <li class="nav-header">STACK</li>
          <li class="nav-item"><span class="nav-link"><i class="nav-icon fas fa-desktop"></i><p>AdminLTE UI</p></span></li>
          <li class="nav-item"><span class="nav-link"><i class="nav-icon fab fa-laravel"></i><p>Laravel Backend</p></span></li>
          <li class="nav-item"><span class="nav-link"><i class="nav-icon fas fa-database"></i><p>DuckDB Analytics</p></span></li>
          <li class="nav-item"><span class="nav-link"><i class="nav-icon fas fa-train"></i><p>Railway Deploy</p></span></li>
        </ul>
      </nav>
    </div>
  </aside>

  <div class="content-wrapper">
    <div class="content-header">
      <div class="container-fluid">
        <div class="row mb-2">
          <div class="col-sm-7">
            <h1 class="m-0">NVDA Reddit Daily Analytics</h1>
            <div class="timeline-note">Global Reddit search: <code>/search.json?q=NVDA&amp;sort=new&amp;t=week</code>. Comments are sampled from the highest-discussion posts to avoid Reddit rate limits.</div>
          </div>
          <div class="col-sm-5">
            <ol class="breadcrumb float-sm-right">
              <li class="breadcrumb-item">AdminLTE</li>
              <li class="breadcrumb-item">Laravel</li>
              <li class="breadcrumb-item active">DuckDB</li>
            </ol>
          </div>
        </div>
      </div>
    </div>

    <section class="content" id="overview">
      <div class="container-fluid">
        <div id="alertBox"></div>

        <div class="row">
          <div class="col-lg-2 col-6"><div class="small-box bg-info"><div class="inner"><h3 id="kPosts">0</h3><p>Posts</p></div><div class="icon"><i class="fas fa-newspaper"></i></div></div></div>
          <div class="col-lg-2 col-6"><div class="small-box bg-success"><div class="inner"><h3 id="kComments">0</h3><p>Reddit Comment Count</p></div><div class="icon"><i class="fas fa-comment-dots"></i></div></div></div>
          <div class="col-lg-2 col-6"><div class="small-box bg-warning"><div class="inner"><h3 id="kSampled">0</h3><p>Sampled Comments</p></div><div class="icon"><i class="fas fa-vial"></i></div></div></div>
          <div class="col-lg-2 col-6"><div class="small-box bg-danger"><div class="inner"><h3 id="kAuthors">0</h3><p>Authors</p></div><div class="icon"><i class="fas fa-users"></i></div></div></div>
          <div class="col-lg-2 col-6"><div class="small-box bg-secondary"><div class="inner"><h3 id="kSubs">0</h3><p>Subreddits</p></div><div class="icon"><i class="fab fa-reddit"></i></div></div></div>
          <div class="col-lg-2 col-6"><div class="small-box bg-light"><div class="inner"><h3 id="kSentiment" class="sentiment-neu">0.00</h3><p>Avg Sentiment</p></div><div class="icon"><i class="fas fa-heartbeat"></i></div></div></div>
        </div>

        <div class="row">
          <section class="col-lg-8 connectedSortable">
            <div class="card" id="volumeCard">
              <div class="card-header"><h3 class="card-title"><i class="fas fa-chart-bar mr-1"></i> Daily Discussion Volume</h3></div>
              <div class="card-body"><canvas id="volumeChart" height="120"></canvas></div>
              <div class="overlay-dark"><i class="fas fa-2x fa-sync-alt fa-spin"></i></div>
            </div>
          </section>
          <section class="col-lg-4 connectedSortable">
            <div class="card" id="sentimentCard">
              <div class="card-header"><h3 class="card-title"><i class="fas fa-wave-square mr-1"></i> Sentiment Trend</h3></div>
              <div class="card-body"><canvas id="sentimentChart" height="245"></canvas></div>
              <div class="overlay-dark"><i class="fas fa-2x fa-sync-alt fa-spin"></i></div>
            </div>
          </section>
        </div>

        <div class="row" id="subreddits">
          <div class="col-lg-6">
            <div class="card">
              <div class="card-header"><h3 class="card-title"><i class="fab fa-reddit mr-1"></i> Subreddit Breakdown</h3></div>
              <div class="card-body table-responsive p-0"><table class="table table-sm table-hover"><thead><tr><th>Subreddit</th><th>Posts</th><th>Reddit Comments</th><th>Sampled</th><th>Avg Score</th><th>Sent.</th></tr></thead><tbody id="subredditRows"></tbody></table></div>
            </div>
          </div>
          <div class="col-lg-6">
            <div class="card">
              <div class="card-header"><h3 class="card-title"><i class="fas fa-tags mr-1"></i> Top Discussion Terms</h3></div>
              <div class="card-body" id="termBox"><span class="text-muted">No terms yet.</span></div>
            </div>
          </div>
        </div>

        <div class="row" id="posts">
          <div class="col-12">
            <div class="card">
              <div class="card-header">
                <h3 class="card-title"><i class="fas fa-fire mr-1"></i> Highest-Discussion NVDA Posts</h3>
                <div class="card-tools"><span class="badge badge-light">click title to open Reddit</span></div>
              </div>
              <div class="card-body table-responsive p-0">
                <table class="table table-sm table-striped table-hover">
                  <thead><tr><th>Date</th><th>Subreddit</th><th>Title</th><th>Score</th><th>Comments</th><th>Sent.</th><th>Author</th></tr></thead>
                  <tbody id="postRows"></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <div class="card">
          <div class="card-header"><h3 class="card-title"><i class="fas fa-project-diagram mr-1"></i> Data Pipeline Mapping</h3></div>
          <div class="card-body">
            <div class="row text-center">
              <div class="col-md-3"><div class="info-box"><span class="info-box-icon bg-info"><i class="fab fa-reddit"></i></span><div class="info-box-content"><span class="info-box-text">Reddit Global Search</span><span class="info-box-number">NVDA · 7 days</span></div></div></div>
              <div class="col-md-3"><div class="info-box"><span class="info-box-icon bg-warning"><i class="fab fa-laravel"></i></span><div class="info-box-content"><span class="info-box-text">Laravel Route</span><span class="info-box-number">/api/refresh</span></div></div></div>
              <div class="col-md-3"><div class="info-box"><span class="info-box-icon bg-success"><i class="fas fa-database"></i></span><div class="info-box-content"><span class="info-box-text">DuckDB Tables</span><span class="info-box-number">posts + comments</span></div></div></div>
              <div class="col-md-3"><div class="info-box"><span class="info-box-icon bg-danger"><i class="fas fa-chart-pie"></i></span><div class="info-box-content"><span class="info-box-text">AdminLTE Dashboard</span><span class="info-box-number">daily analytics</span></div></div></div>
            </div>
          </div>
        </div>
      </div>
    </section>
  </div>

  <footer class="main-footer">
    <strong>NVDA Reddit Analytics</strong> · AdminLTE frontend · Laravel backend · DuckDB analytical engine · Railway deployment.
    <div class="float-right d-none d-sm-inline-block"><span id="generatedAt"></span></div>
  </footer>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/js/adminlte.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
let volumeChart = null;
let sentimentChart = null;

const fmt = new Intl.NumberFormat('en-US');
const $id = (id) => document.getElementById(id);

function esc(value) {
  return String(value ?? '').replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
}

function sentClass(v) {
  const n = Number(v || 0);
  if (n > 0.05) return 'sentiment-pos';
  if (n < -0.05) return 'sentiment-neg';
  return 'sentiment-neu';
}

function setLoading(on) {
  ['volumeCard', 'sentimentCard'].forEach(id => $id(id).classList.toggle('loading', on));
  $id('refreshBtn').disabled = on;
  $id('refreshBtn').innerHTML = on ? '<i class="fas fa-sync-alt fa-spin mr-1"></i> Loading...' : '<i class="fas fa-sync-alt mr-1"></i> Refresh Reddit Data';
}

function showAlert(kind, text) {
  $id('alertBox').innerHTML = `<div class="alert alert-${kind} alert-dismissible"><button type="button" class="close" data-dismiss="alert">&times;</button>${text}</div>`;
}

function updateCards(data) {
  const t = data.totals || {};
  $id('kPosts').textContent = fmt.format(t.posts || 0);
  $id('kComments').textContent = fmt.format(t.reddit_comment_count || 0);
  $id('kSampled').textContent = fmt.format(t.sampled_comments || 0);
  $id('kAuthors').textContent = fmt.format(t.authors || 0);
  $id('kSubs').textContent = fmt.format(t.subreddits || 0);
  const sentiment = Number(t.avg_sentiment || 0);
  $id('kSentiment').textContent = sentiment.toFixed(2);
  $id('kSentiment').className = sentClass(sentiment);
  $id('generatedAt').textContent = data.generated_at ? `Generated ${data.generated_at}` : '';
  if (data.last_refresh && data.last_refresh.refreshed_at) {
    $id('lastRefresh').textContent = `Last refresh: ${data.last_refresh.refreshed_at}`;
  }
}

function updateCharts(data) {
  const daily = data.daily || [];
  const labels = daily.map(x => x.date);
  const posts = daily.map(x => x.posts || 0);
  const sampled = daily.map(x => x.sampled_comments || 0);
  const commentCount = daily.map(x => x.reddit_comment_count || 0);
  const sentiment = daily.map(x => Number(x.avg_sentiment || 0));

  if (volumeChart) volumeChart.destroy();
  volumeChart = new Chart($id('volumeChart'), {
    type: 'bar',
    data: { labels, datasets: [
      { label: 'Posts', data: posts },
      { label: 'Reddit comment count', data: commentCount },
      { label: 'Sampled comments', data: sampled }
    ]},
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }}, scales: { y: { beginAtZero: true }} }
  });

  if (sentimentChart) sentimentChart.destroy();
  sentimentChart = new Chart($id('sentimentChart'), {
    type: 'line',
    data: { labels, datasets: [{ label: 'Avg sentiment', data: sentiment, tension: .3, fill: false }]},
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }}, scales: { y: { suggestedMin: -0.5, suggestedMax: 0.5 }} }
  });
}

function updateSubreddits(data) {
  const rows = (data.subreddits || []).map(r => `
    <tr>
      <td><span class="badge badge-dark">r/${esc(r.subreddit)}</span></td>
      <td>${fmt.format(r.posts || 0)}</td>
      <td>${fmt.format(r.reddit_comment_count || 0)}</td>
      <td>${fmt.format(r.sampled_comments || 0)}</td>
      <td>${esc(r.avg_score ?? '')}</td>
      <td class="${sentClass(r.avg_sentiment)}">${Number(r.avg_sentiment || 0).toFixed(2)}</td>
    </tr>`).join('');
  $id('subredditRows').innerHTML = rows || '<tr><td colspan="6" class="text-muted">No data. Click Refresh Reddit Data.</td></tr>';
}

function updateTerms(data) {
  const html = (data.terms || []).slice(0, 30).map(t => `<span class="chip term-chip">${esc(t.term)} <b>${fmt.format(t.count)}</b></span>`).join('');
  $id('termBox').innerHTML = html || '<span class="text-muted">No terms yet.</span>';
}

function updatePosts(data) {
  const rows = (data.posts || []).map(p => {
    const url = p.reddit_url || '#';
    const created = (p.created_at || '').slice(0, 10);
    return `<tr>
      <td class="text-mono">${esc(created)}</td>
      <td><span class="badge badge-secondary">r/${esc(p.subreddit)}</span></td>
      <td class="title-cell"><a href="${esc(url)}" target="_blank" rel="noopener">${esc(p.title)}</a></td>
      <td>${fmt.format(p.score || 0)}</td>
      <td>${fmt.format(p.reddit_comment_count || 0)}</td>
      <td class="${sentClass(p.sentiment)}">${Number(p.sentiment || 0).toFixed(2)}</td>
      <td>${esc(p.author)}</td>
    </tr>`;
  }).join('');
  $id('postRows').innerHTML = rows || '<tr><td colspan="7" class="text-muted">No data. Click Refresh Reddit Data.</td></tr>';
}

function render(data) {
  if (!data.ok) throw new Error(data.error || 'Unknown backend error');
  updateCards(data);
  updateCharts(data);
  updateSubreddits(data);
  updateTerms(data);
  updatePosts(data);
  if (data.needs_refresh) showAlert('warning', esc(data.message || 'No DuckDB data yet. Click Refresh Reddit Data.'));
  else $id('alertBox').innerHTML = '';
  if (data.refresh && data.refresh.errors && data.refresh.errors.length) {
    showAlert('warning', `Refresh finished with Reddit warnings:<br><pre class="mb-0">${esc(data.refresh.errors.join('\n'))}</pre>`);
  }
}

async function loadAnalytics(refresh=false) {
  setLoading(true);
  try {
    const endpoint = refresh ? '/api/refresh?days=7' : '/api/analytics?days=7';
    const r = await fetch(endpoint, { headers: { 'Accept': 'application/json' }});
    const data = await r.json();
    if (!r.ok) throw new Error(data.error || `${r.status} ${r.statusText}`);
    render(data);
  } catch (err) {
    showAlert('danger', `<b>Backend error:</b> ${esc(err.message)}<br><span class="text-muted">Check Railway logs, Python dependencies, and Reddit rate limits.</span>`);
  } finally {
    setLoading(false);
  }
}

$id('refreshBtn').addEventListener('click', () => loadAnalytics(true));
loadAnalytics(false);
</script>
</body>
</html>
