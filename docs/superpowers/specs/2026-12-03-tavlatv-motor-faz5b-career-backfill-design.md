# TavlaTVMotor Faz-5b — career/rank motora + geçmiş backfill (güvenlik-önce) — Tasarım

**Tarih:** 2026-12-03
**Durum:** Taslak — onay bekliyor
**İlgili:** [[tavlatv-motor-gnubg-degistirme-projesi]] · Faz-5a (×2 bonus + motor_pr_decisions, main) · [[gec-pr-bonusu-canli-rating-sisme-2026-11-30]] · [[gnubg-pr-heal-*]] backfill scar'ları

## Niyet ve neden

Faz-5 PR-türevli rating'i motora taşıyor. 5a ileri-parçayı yaptı (×2 bonus + motor_pr_decisions).
5b = **career PR + rank_key'i motora** + geçmiş tüm maçları motorla analiz (backfill). Recon:
- `CareerPrService::recalc` = `Σ(gnubg_pr × pr_decisions)/Σpr_decisions` → users.career_pr CACHE. **İdempotent recompute** (zincir değil). `recalcAll()` tüm oyuncular + rank_key tazeler.
- `RankService` rank_key = f(rating, career_pr, ep). career_pr motor olunca rank_key doğal takip (`rank:refresh`).
- Temel Elo (users.rating/rating_after) = win/loss → motor DOKUNMAZ.

**KARAR (kullanıcı): yalnız (X) career/rank recompute + güvenlik-önce.** Geçmiş ×2/rating zincir-replay
(Y) KAPSAM DIŞI (en-risk, küçük etki). Base Elo + geçmiş ×2 olduğu gibi kalır.

## Hedefler

- **Backfill:** geçmiş TÜM uygun maçlara motor analizi (motor_review + motor_pr + motor_pr_decisions).
  Resumable (motor_pr/review null cursor), idempotent, çöp-kalkanlı + no-fake, DEDİKE backfill kuyruğu
  (canlıyı aç bırakmaz), A2 havuzu.
- **Career flag `gnubg.motor_career`** (bool, default false): açıkken `CareerPrService::recalc`
  motor_pr/motor_pr_decisions okur (resolver); kapalı → gnubg (mevcut). rank_key career_pr'dan türer.
- **Doğrulama kapısı:** `tavla:motor-career-diff` komutu — career PR'ı motor vs gnubg HESAPLAR AMA YAZMAZ;
  dağılım + rütbe-kayması raporu (go/no-go). "Kontrollü backfill"in kapısı.
- **Geri-alınabilir:** flag off → `careerpr:rebuild` → gnubg career. motor_pr/review kolonları kalır (kullanılmaz).
- **Sıra (operasyonel):** backfill-tümü → motor-career-diff → KARAR → flag on → careerpr:rebuild → rank:refresh.

## Hedef-olmayanlar / Anti-hedefler

- **(Y) rating zincir-replay / geçmiş ×2 yeniden-türetme — KAPSAM DIŞI.** Base Elo + geçmiş ×2 dokunulmaz.
- Forward ×2 (5a) / gösterim (4a/4b) — bu planda değil.
- **Backfill BİTMEDEN career-flag flip** → kısmi motor datasıyla yanlış rütbe (ANTI; sıra zorunlu).
- Mass-dispatch canlı 'reviews' kuyruğunu aç bırakmak (ANTI; dedike kuyruk).
- Bozuk `.mat` → sahte motor_pr → career zehirlenmesi (ANTI; çöp-kalkanı + no-fake → null → dışla).
- Geri-alınamaz (ANTI; gnubg_pr/career-gnubg daima türetilebilir).

## Kısıtlar

- gnubg_pr + mevcut career_pr türevi KORUNUR (flag off → gnubg recalc = eski). Reversible.
- İdempotent + resumable (motor_review/motor_pr IS NULL cursor); yarıda kesme güvenli.
- Eligibility = gnubg career filtresinin AYNISI (`match_type!=ai`, room_code dolu, pr_decisions≥MIN).
- Çöp-kalkanı (prFromReviewLog OBVIOUS/CHK_LOSS_MAX/CUBE_EQ_SANE) + no-fake → bozuk → motor_pr null.
- Backfill DEDİKE kuyruk (bulk/backfill, canlı 'reviews'tan izole) + A2 heavy havuzu.

## Mevcut durum (buldum)

- `MotorReviewBackfill` (Faz-4a, `tavla:motor-review-backfill`): admin + motor_review-null maçlara
  `MotorShadowPrJob::dispatch`. 5b: admin filtresini kaldır (`--all` / tüm-uygun) + dedike kuyruk.
- `MotorShadowPrJob` (5a sonrası): motor_review + motor_pr + motor_pr_decisions yazar. Backfill bunu
  dispatch eder → geçmiş datayı üretir.
- `CareerPrService::recalc` (satır 60-98): `whereNotNull('gnubg_pr')` + `Σ(gnubg_pr×pr_decisions)/Σ`
  → career_pr/career_pr_matches/career_pr_decisions cache; sonra rank_key tazeler. `recalcAll(chunk)`.
- `RankService` + `rank:refresh` + `careerpr:rebuild` (recalcAll) mevcut tooling.

## Yaklaşımlar

- **(X) SEÇİLDİ — backfill + recompute + Δ-kapı.** Aşağıdaki tasarım.
- (X') on-the-fly COALESCE career (backfill YOK, maç-başı motor?motor:gnubg hibrit) — elendi: motor/gnubg
  karışık career (motor-only amacına aykırı); backfill yine de "tam motor" için gerekir.
- (Y) rating zincir-replay — elendi (en-risk, küçük etki; kullanıcı KAPSAM DIŞI dedi).

## Tasarım (nasıl — kararlar)

### 1) Backfill (tüm geçmiş)
- `MotorReviewBackfill`'e `--all` bayrağı: admin-id filtresi yerine TÜM uygun (`match_type!=ai` +
  room_code dolu) + motor_pr NULL maçlar. chunkById + `--limit`. Dispatch `MotorShadowPrJob` AMA
  dedike kuyruğa (`->onQueue('reviews-bulk')` veya mevcut backfill kuyruğu — canlı 'reviews'tan izole;
  CLAUDE.md starvation kuralı). Resumable (motor_pr null cursor). best-effort (motor down → atla, retry).

### 2) Career flag + İKİ PR-kaynağı servisini motorla
- config `gnubg.motor_career` = `env('GNUBG_MOTOR_CAREER', false)` (bool).
- **İKİ servis aynı `Σ(pr × decisions)/Σ` formülünü AYRI kod yollarında hesaplar — İKİSİ de motorlanmalı:**
  - `CareerPrService::recalc` + `eligibleMatches` → `users.career_pr` (profil "Kariyer PR").
  - `RankProgress::forUser` → `rank_window_pr` → `RankService` → `users.rank_key` (RÜTBE). ⚠ rank_key
    career_pr'ı DEĞİL rank_window_pr'ı kullanır (RankProgress docstring: "window_pr = kariyer PR ile AYNI
    değer, pencere kaldırıldı"). career'i motorlayıp RankProgress'i unutursak **rütbe DEĞİŞMEZ** — bu
    yüzden ikisi de.
- Her ikisinde: `$prCol`/`$decCol` = `motor_career` açıkken `motor_pr`/`motor_pr_decisions`; kapalı →
  `gnubg_pr`/`pr_decisions`. `whereNotNull($prCol)` + eligibility gate (`$decCol >= MIN_PR_DECISIONS`)
  da $prCol/$decCol kullanır. Σ formülü aynı. `careerpr:rebuild`(recalcAll) + `rank:refresh`(refreshAll) re-türetir.

## Builder-check çözümleri (benim kararlarım — fresh-builder gözden geçirdi)

**Ç1 — motor_pr_decisions "yok" (yanlış-alarm).** Builder primary tree'den (motor-perf-movefilter)
okudu; **motor_pr_decisions + MotorShadowPrJob yazımı Faz-5a'da (main, ac670a580)** — bu dalda değil.
**Karar:** 5b worktree'si MAIN'den açılmalı (5a dahil); orada mevcut.

**Ç2 — motor career ağırlığı.** **Karar:** motor career `motor_pr_decisions` ağırlığı kullanır (motor_pr
ile tutarlı), gnubg'nin pr_decisions'ı DEĞİL. `$decCol=motor_pr_decisions` flag açıkken.

**Ç3 — eligibility MIN gate.** **Karar:** flag açıkken `whereNotNull(motor_pr)` + `motor_pr_decisions
>= MIN_PR_DECISIONS` (motor'un kendi sayısı); karışık gnubg-gate değil.

**Ç4 — backfill kuyruk.** **Karar:** dispatch-ANINDA override — `MotorShadowPrJob::dispatch($id)
->onQueue('<bulk>')` (constructor 'reviews' default'u canlı tek-maç yolu için KALIR; backfill dispatch
bulk'a ezer). Bulk kuyruk adı mevcut backfill desenini izler (reviews-bulk/bulk).

**Ç5 — rank rank_window_pr kullanır, career_pr değil (GERÇEK açık).** Yukarıda (2) çözüldü:
RankProgress::forUser DE motorlanır. `motor-career-diff` **window_pr'ı** (RankProgress) motor vs gnubg
hesaplamalı (rank_key'i süren alan) — salt career_pr değil.

### 3) Doğrulama kapısı
- `tavla:motor-career-diff` komutu: her oyuncu (veya `--limit`) için career PR'ı HEM motor HEM gnubg
  kolonlarından hesapla (YAZMADAN, bellek-içi), rank_key'i her ikisiyle türet; raporla:
  kaç oyuncu rütbe değiştirir, |Δcareer_pr| ort/max, dağılım tablosu. Commit YOK. Backfill sonrası çalışır.

### 4) Aktivasyon sırası (operasyonel, kod değil)
backfill `--all` (tümü dolana dek) → `motor-career-diff` (go/no-go) → `GNUBG_MOTOR_CAREER=true` →
`careerpr:rebuild` (recalcAll motor) → `rank:refresh`. Geri al: `=false` → `careerpr:rebuild` (gnubg).

## Test stratejisi
- CareerPrService: flag off → gnubg_pr türevi (mevcut testler yeşil, regresyon). flag on → motor_pr/
  motor_pr_decisions türevi (career_pr motor değeri). motor_pr null maç → career'dan dışlanır (zehir yok).
- Backfill `--all`: admin OLMAYAN + motor_pr-null uygun maça da dispatch (Faz-4a admin-filtresi kalktı);
  ineligible (ai/room_code-yok) dispatch YOK; dedike kuyruğa gider (canlı 'reviews' değil).
- motor-career-diff: career PR'ı motor+gnubg hesaplar AMA users.career_pr'ı YAZMAZ (DB değişmez assert);
  rütbe-değişim sayısı döner.

## Review Focus
- Bozuk/eksik `.mat` geçmiş maçı → motor reviewMatch çöp → çöp-kalkanı → motor_pr null → career'dan
  dışlanır (gnubg gibi), career zehirlenmez. → CareerPrService + backfill testi.
- career-flag backfill BİTMEDEN açılırsa → kısmi motor datası → eksik career. → doc sıra + diff-kapı; test: flag on + motor_pr kısmi → yalnız motor_pr olanlardan hesaplar (düşük kapsam GÖRÜNÜR, sessiz bozulma değil).
- Backfill mass-dispatch canlı 'reviews' kuyruğunu aç bırakırsa → dedike kuyruk. → backfill testi (onQueue).
- motor-career-diff users.career_pr'ı MUTATE ederse → dry-run ihlali. → test (DB değişmez).
- flag off → career gnubg türevi bit-bit (reversibility). → regresyon testi.

## Builder'a bırakılan
- `$prCol`/`$decCol` dinamik kolon erişiminin CareerPrService recalc + eligibleMatches'teki tam yerleri.
- Dedike backfill kuyruğunun tam adı (mevcut backfill kuyruk desenini izle — reviews-bulk/bulk).
- motor-career-diff'in çıktı biçimi (tablo/özet) + örnekleme stratejisi (--limit).
