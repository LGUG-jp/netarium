    <main
        id="canvas"
        aria-label="ネットワークトポロジー描画エリア"
    >
        <div id="world">
            <div
                id="canvas-coordinate-guide"
                class="canvas-coordinate-guide"
                aria-hidden="true"
            >
                <div class="canvas-origin-label">
                    0, 0
                </div>

                <div
                    class="
                        canvas-unavailable
                        canvas-unavailable-top
                    "
                >
                    <span>配置不可</span>
                </div>

                <div
                    class="
                        canvas-unavailable
                        canvas-unavailable-left
                    "
                >
                    <span>配置不可</span>
                </div>
            </div>

            <div
                id="floor-plan-layer"
                class="floor-plan-layer"
                aria-hidden="true"
            ></div>

            <svg
                id="link-layer"
                class="link-layer"
                aria-hidden="true"
            ></svg>

            <div id="canvas-note-layer" class="canvas-note-layer"></div>

            <div id="device-layer"></div>

            <!-- 配置モード用ゴーストプレビュー -->
            <div
                id="placement-ghost"
                class="placement-ghost"
                aria-hidden="true"
                hidden
            >
                <div class="placement-ghost-icon-wrap">
                    <img id="placement-ghost-icon" class="placement-ghost-icon" src="" alt="">
                </div>
                <span id="placement-ghost-label" class="placement-ghost-label"></span>
            </div>
        </div>
        <div
            id="canvas-selection-box"
            class="canvas-selection-box"
            aria-hidden="true"
            hidden
        ></div>
        <section id="rack-view" class="rack-view" aria-label="ラック搭載図" hidden></section>

    </main>

    <section id="rack-help-popover" class="help-popover" role="dialog" aria-labelledby="rack-help-title" hidden>
        <header class="help-popover-header">
            <h2 id="rack-help-title">ラック搭載図の使い方</h2>
            <button type="button" class="modal-close-btn" aria-label="閉じる">×</button>
        </header>
        <div class="help-popover-content" tabindex="0">
            <ol>
                <li>前面・背面の空き U をクリックまたはドラッグして選びます。同じ列内の選択はハーフ幅、左右をまたぐ選択は全幅です。</li>
                <li>搭載設定で既存機器を選ぶか新しい機器を登録し、面・幅・U 範囲・奥行き（半分／全体）を確認して搭載します。</li>
            </ol>
            <ul>
                <li><strong>棚板：</strong>左パレットの「棚板」で空き U を選び、全幅の棚板に小型機器を追加できます。</li>
                <li><strong>移動・取り外し：</strong>搭載機器を空き U へドラッグできます。「ラックから外す」で取り外しても、機器は台帳に残ります。</li>
                <li>ラック自体を物理配置図へ置く操作とは別です。<a href="help-views.html#rack-views" target="_blank" rel="noopener">利用ガイド：ラックビューと棚板（別タブ）</a></li>
            </ul>
        </div>
    </section>
