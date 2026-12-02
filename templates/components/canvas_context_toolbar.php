    <div
        id="canvas-context-toolbar"
        class="canvas-context-toolbar"
        hidden
        role="toolbar"
        aria-label="キャンバス操作"
        aria-hidden="true"
    >
        <div class="canvas-context-toolbar-content" data-canvas-context="rack-range" aria-label="ラック搭載範囲" hidden>
            <strong id="rack-range-summary" role="status"></strong>
            <button id="rack-range-mount-btn" type="button" class="btn btn-primary btn-sm">搭載</button>
            <button id="rack-range-cancel-btn" type="button" class="btn btn-secondary btn-sm">キャンセル</button>
        </div>
        <div
            class="canvas-context-toolbar-content"
            data-canvas-context="floor-plan"
            aria-label="フロア図面調整"
            hidden
        >
            <strong>図面調整</strong>
            <div class="floor-plan-toolbar-opacity-group" role="group" aria-label="図面の不透明度">
                <label class="floor-plan-toolbar-opacity" for="floor-plan-opacity">不透明度
                    <span class="floor-plan-toolbar-range">
                        <input id="floor-plan-opacity" type="range" min="10" max="100" step="1" value="100"
                            aria-label="図面の不透明度（%）">
                        <span class="floor-plan-opacity-ticks" aria-hidden="true"><i></i><i></i><i></i></span>
                    </span>
                </label>
                <input id="floor-plan-opacity-value" type="number" min="10" max="100" step="1" value="100"
                    aria-label="図面の不透明度（%）" aria-describedby="floor-plan-opacity-error"><span>%</span>
                <span id="floor-plan-opacity-error" class="floor-plan-opacity-error" role="status" hidden>10〜100の整数を入力してください。未確定の不透明度は保存しません。</span>
            </div>
            <div class="floor-plan-toolbar-rotation" role="group" aria-label="図面の回転">
                <label for="floor-plan-rotation">回転</label>
                <button id="floor-plan-rotate-left" type="button" class="btn btn-secondary btn-sm" title="左へ0.1度回転" aria-label="左へ0.1度回転">↶</button>
                <input id="floor-plan-rotation" type="number" min="-180" max="180" step="0.1" value="0.0"
                    aria-label="図面の回転角度（度）" aria-describedby="floor-plan-rotation-error"><span>°</span>
                <button id="floor-plan-rotate-right" type="button" class="btn btn-secondary btn-sm" title="右へ0.1度回転" aria-label="右へ0.1度回転">↷</button>
                <span id="floor-plan-rotation-error" class="floor-plan-rotation-error" role="status" hidden>-180〜180の数値を小数第1位までで入力してください。未確定の角度は保存しません。</span>
            </div>
            <span id="floor-plan-temporary-visible" class="form-support" role="status" hidden>非表示の図面を一時表示中</span>
            <div class="floor-plan-toolbar-actions" role="group" aria-label="図面調整の操作">
                <button id="floor-plan-reset-btn" type="button" class="btn btn-secondary btn-sm"
                    title="位置を原点、サイズを100%へ戻します。不透明度・角度・表示状態は保持します">位置・サイズをリセット</button>
                <button id="floor-plan-help-btn" type="button" class="btn btn-tertiary btn-sm"
                    aria-label="図面調整の使い方" aria-expanded="false" aria-controls="floor-plan-help-popover">？使い方</button>
                <button id="floor-plan-finish-btn" type="button" class="btn btn-primary btn-sm"
                    >完了</button>
            </div>
        </div>
        <div class="canvas-context-toolbar-content link-route-toolbar"
            data-canvas-context="link-route" aria-label="接続経路編集" hidden>
            <div class="link-route-toolbar-summary">
                <strong>経路調整</strong>
            </div>
            <div class="link-route-toolbar-actions" role="group" aria-label="折れの調整">
                <button id="link-route-add-btn" type="button" class="btn btn-secondary btn-sm">折れを追加</button>
                <button id="link-route-remove-btn" type="button" class="btn btn-danger btn-secondary btn-sm">折れを削除</button>
            </div>
            <div class="link-route-toolbar-actions" role="group" aria-label="調整の終了">
                <button id="link-route-finish-btn" type="button" class="btn btn-primary btn-sm">完了</button>
            </div>
        </div>
        <div class="canvas-context-toolbar-content canvas-note-toolbar"
            data-canvas-context="canvas-note" aria-label="メモの編集" hidden>
            <strong>メモ</strong>
            <div class="canvas-note-toolbar-field">
                <span>背景色</span>
                <div class="canvas-note-color-control">
                    <button id="note-background-color" type="button" class="canvas-note-color-trigger"
                        aria-label="背景色" aria-haspopup="menu" aria-expanded="false" aria-controls="note-background-color-options">
                        <span class="canvas-note-color-swatch" aria-hidden="true" data-color="#FFF3B0"></span>
                        <svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="m3 4.5 3 3 3-3" stroke="currentColor" stroke-width="1.5"/></svg>
                    </button>
                    <div id="note-background-color-options" class="canvas-note-color-options" role="menu" aria-label="背景色" hidden>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#FFF3B0" aria-label="黄" title="黄"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#FCE7F3" aria-label="ピンク" title="ピンク"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#FFEDD5" aria-label="オレンジ" title="オレンジ"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#DCFCE7" aria-label="緑" title="緑"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#DBEAFE" aria-label="青" title="青"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#EDE9FE" aria-label="紫" title="紫"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#E5E7EB" aria-label="グレー" title="グレー"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#FFFFFF" aria-label="白" title="白"></button>
                    </div>
                </div>
            </div>
            <label class="canvas-note-toolbar-field" for="note-opacity">不透明度
                <input id="note-opacity" type="range" min="20" max="100" step="1" value="85"
                    aria-describedby="note-opacity-value">
                <output id="note-opacity-value" for="note-opacity">85%</output>
            </label>
            <label class="canvas-note-toolbar-field" for="note-font-size">文字サイズ
                <input id="note-font-size" type="number" min="12" max="32" step="1" value="14">
                <span>px</span>
            </label>
            <div class="canvas-note-toolbar-field">
                <span>文字色</span>
                <div class="canvas-note-color-control">
                    <button id="note-text-color" type="button" class="canvas-note-color-trigger"
                        aria-label="文字色" aria-haspopup="menu" aria-expanded="false" aria-controls="note-text-color-options">
                        <span class="canvas-note-color-swatch" aria-hidden="true" data-color="#263238"></span>
                        <svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="m3 4.5 3 3 3-3" stroke="currentColor" stroke-width="1.5"/></svg>
                    </button>
                    <div id="note-text-color-options" class="canvas-note-color-options" role="menu" aria-label="文字色" hidden>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#263238" aria-label="黒" title="黒"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#FFFFFF" aria-label="白" title="白"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#B91C1C" aria-label="赤" title="赤"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#1D4ED8" aria-label="青" title="青"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#6B7280" aria-label="グレー" title="グレー"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#166534" aria-label="緑" title="緑"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#7E22CE" aria-label="紫" title="紫"></button>
                        <button type="button" class="canvas-note-color-option" role="menuitemradio" aria-checked="false" tabindex="-1" data-color="#92400E" aria-label="茶" title="茶"></button>
                    </div>
                </div>
            </div>
            <div class="canvas-note-toolbar-actions" role="group" aria-label="メモの操作">
                <button id="note-delete-btn" type="button" class="btn btn-danger btn-secondary btn-sm">削除</button>
                <button id="note-finish-btn" type="button" class="btn btn-primary btn-sm">完了</button>
            </div>
        </div>
    </div>

    <section id="floor-plan-help-popover" class="help-popover help-popover-wide" role="dialog" aria-labelledby="floor-plan-help-title" hidden>
        <header class="help-popover-header">
            <h2 id="floor-plan-help-title">図面調整の使い方</h2>
            <button type="button" class="modal-close-btn" aria-label="閉じる">×</button>
        </header>
        <div class="help-popover-content" tabindex="0">
            <ul id="floor-plan-editor-help">
                <li><strong>移動：</strong>図面をドラッグ。図面にフォーカスして矢印キーでも移動（Shift で 10 倍）。</li>
                <li><strong>拡大・縮小（5〜200%）：</strong>四隅をドラッグ。四隅にフォーカスして上／右で拡大、下／左で縮小（1%、Shift で 10%）。ホイールはキャンバス全体のズーム。</li>
                <li><strong>不透明度・回転：</strong>不透明度は 10〜100%（整数）。スライダー操作は数値欄の入力を置き換えます。回転は −180〜180 度（小数第 1 位まで）。ボタンは 0.1 度刻みで、0 で角度だけを戻します。</li>
                <li><strong>自動保存：</strong>操作の確定時に保存。数値は Enter または入力欄から離れると確定し、不正な値は保存しません。競合・認証失効・画面切替では未確定の入力を破棄します。</li>
                <li><strong>終了：</strong>「完了」またはヘルプを閉じて Esc。移動・拡大縮小の途中では、その操作だけを取り消します。確定済みの変更は戻しません。</li>
                <li><strong>保存できないとき：</strong>フッターで状態を確認します。失敗は「保存」、未確認は「保存状態を確認」、競合はビュー管理で対象ビューを再読込します。</li>
                <li><a href="help-views.html#floor-plans" target="_blank" rel="noopener">利用ガイド：フロア図面（別タブ）</a></li>
            </ul>
        </div>
    </section>

    <section id="link-route-help-popover" class="help-popover" role="dialog" aria-labelledby="link-route-help-title" hidden>
        <header class="help-popover-header">
            <h2 id="link-route-help-title">経路調整の使い方</h2>
            <button type="button" class="modal-close-btn" aria-label="閉じる">×</button>
        </header>
        <div class="help-popover-content" tabindex="0">
            <ul>
                <li id="link-route-help">ドラッグで移動。水平区間は上下、垂直区間は左右に動かせます。</li>
                <li>矢印キーでも移動できます（Shift＋矢印キーで大きく移動）。</li>
                <li>「折れを追加」「折れを削除」で曲がりを増減（最大 8 点）。</li>
                <li>変更は自動保存。「完了」またはヘルプを閉じた状態で Esc を押すと調整を終了。</li>
                <li>手動調整をすべて戻すには、右パネルの「自動経路」を選択。</li>
            </ul>
        </div>
    </section>
