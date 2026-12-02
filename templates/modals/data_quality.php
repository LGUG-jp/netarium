    <div
        id="data-quality-overlay"
        class="placement-manager-overlay"
        hidden
    >
        <section
            class="placement-manager-dialog data-quality-dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="data-quality-title"
            tabindex="-1"
        >
            <header class="placement-manager-header">
                <div class="modal-header-heading">
                    <h2 id="data-quality-title">データ品質診断</h2>
                    <button
                        id="data-quality-help-btn"
                        type="button"
                        class="btn btn-tertiary btn-sm"
                        aria-label="データ品質の診断結果について"
                        aria-expanded="false"
                        aria-controls="data-quality-help-popover"
                    >
                        ？診断結果について
                    </button>
                </div>

                <button
                    type="button"
                    class="modal-close-btn"
                    id="close-data-quality-btn"
                    aria-label="閉じる"
                >
                    ×
                </button>
            </header>

            <section id="data-quality-help-popover" class="help-popover" role="dialog" aria-labelledby="data-quality-help-title" hidden>
                <header class="help-popover-header">
                    <h2 id="data-quality-help-title">診断結果について</h2>
                    <button type="button" class="modal-close-btn" aria-label="閉じる">×</button>
                </header>
                <div class="help-popover-content" tabindex="0">
                    <ul>
                        <li><strong>診断対象：</strong>データベースに保存済みの機器・配置・接続などを調べます。入力途中や保存待ちの変更は含みません。</li>
                        <li><strong>重大度：</strong>「エラー」は参照先の欠落や形式不正などの重大な問題。「警告」は未配置や IP の重複など確認・修正を勧める問題。「情報」はポート未指定や保守期限が近いなど運用上の確認項目です。</li>
                        <li><strong>問題件数：</strong>機器数ではなく診断問題のグループ数です。たとえば複数機器で同じ IP が重複していても、その重複グループは 1 件です。</li>
                        <li><strong>設定不要：</strong>指定した未入力項目を通常の一覧と件数から除外します。値を入力して解決した状態ではありません。「設定不要も表示」で対象を再表示できます。</li>
                        <li><a href="help-insights.html#data-quality" target="_blank" rel="noopener">利用ガイド：データ品質診断（別タブ）</a></li>
                    </ul>
                </div>
            </section>

            <div class="data-quality-body">
                <section
                    class="data-quality-summary"
                    aria-label="診断件数"
                >
                    <button
                        type="button"
                        class="data-quality-summary-card data-quality-summary-error"
                        data-quality-severity="error"
                        id="select-data-quality-severity-btn"
                        title="エラーのみ表示"
                    >
                        <span class="data-quality-summary-label">
                            <span class="data-quality-summary-dot is-error" aria-hidden="true">●</span>
                            エラー
                        </span>
                        <strong id="data-quality-error-count">
                            0
                        </strong>
                    </button>

                    <button
                        type="button"
                        class="data-quality-summary-card data-quality-summary-warning"
                        data-quality-severity="warning"
                        id="select-data-quality-severity-btn-2"
                        title="警告のみ表示"
                    >
                        <span class="data-quality-summary-label">
                            <span class="data-quality-summary-dot is-warning" aria-hidden="true">▲</span>
                            警告
                        </span>
                        <strong id="data-quality-warning-count">
                            0
                        </strong>
                    </button>

                    <button
                        type="button"
                        class="data-quality-summary-card data-quality-summary-info"
                        data-quality-severity="info"
                        id="select-data-quality-severity-btn-3"
                        title="情報のみ表示"
                    >
                        <span class="data-quality-summary-label">
                            <span class="data-quality-summary-dot is-info" aria-hidden="true">ℹ</span>
                            情報
                        </span>
                        <strong id="data-quality-info-count">
                            0
                        </strong>
                    </button>

                    <button
                        type="button"
                        class="data-quality-summary-card data-quality-summary-total is-active"
                        data-quality-severity=""
                        id="select-data-quality-severity-btn-4"
                        title="すべての問題を表示"
                    >
                        <span class="data-quality-summary-label">
                            合計
                        </span>
                        <strong id="data-quality-total-count">
                            0
                        </strong>
                    </button>
                </section>

                <div class="data-quality-meta-row">
                    <p id="data-quality-meta">
                        未診断
                    </p>

                    <button
                        id="data-quality-refresh-btn"
                        type="button"
                    >
                        再診断
                    </button>
                </div>

                <div
                    id="data-quality-notices"
                    class="data-quality-notices"
                    aria-live="polite"
                    hidden
                ></div>

                <div class="data-quality-layout">
                    <aside
                        class="data-quality-sidebar"
                        aria-label="診断カテゴリ"
                    >
                        <h3>診断カテゴリ</h3>

                        <div
                            id="data-quality-category-list"
                            class="data-quality-category-list"
                        ></div>
                    </aside>

                    <main class="data-quality-main">
                        <div class="data-quality-list-header">
                            <div class="data-quality-list-header-info">
                                <h3 id="data-quality-list-title">
                                    すべての問題
                                </h3>

                                <p id="data-quality-filter-summary">
                                    0件
                                </p>
                            </div>

                            <div
                                id="data-quality-filter-chips"
                                class="data-quality-filter-chips"
                                hidden
                            ></div>

                            <div class="data-quality-list-header-actions">
                                <label class="data-quality-suppressed-toggle" for="data-quality-show-suppressed">
                                    <input type="checkbox" id="data-quality-show-suppressed" aria-controls="data-quality-issue-list">
                                    <span><span id="data-quality-suppressed-label">設定不要も表示</span>（<span id="data-quality-suppressed-count">0</span>項目）</span>
                                </label>

                                <button
                                    id="data-quality-clear-filter-btn"
                                    type="button"
                                    disabled
                                >
                                    すべて解除
                                </button>
                            </div>
                        </div>

                        <div
                            id="data-quality-status"
                            class="data-quality-status"
                            role="status"
                            aria-live="polite"
                        >
                            診断結果を読み込んでいません。
                        </div>

                        <div
                            id="data-quality-issue-list"
                            class="data-quality-issue-list"
                            hidden
                        ></div>
                    </main>
                </div>
            </div>

            <footer class="placement-manager-footer">
                <p>
                    問題件数は、機器数ではなく
                    診断問題のグループ数です。
                </p>

            </footer>
        </section>
    </div>
