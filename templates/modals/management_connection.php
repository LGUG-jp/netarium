    <!-- 機器管理画面への接続確認ダイアログ -->
    <div
        id="management-connection-overlay"
        class="placement-manager-overlay"
        hidden
    >
        <section
            id="management-connection-dialog"
            class="
                placement-manager-dialog
                management-connection-dialog
            "
            role="dialog"
            aria-modal="true"
            aria-labelledby="management-connection-title"
            aria-describedby="management-connection-description"
            tabindex="-1"
        >
            <header class="placement-manager-header">
                <div>
                    <h2 id="management-connection-title">
                        機器へ接続
                    </h2>
                </div>

                <button
                    type="button"
                    class="modal-close-btn"
                    id="close-management-connection-dialog-btn"
                    aria-label="閉じる"
                >
                    ×
                </button>
            </header>

            <div class="management-connection-content">
                <p id="management-connection-description" class="management-connection-description">
                    接続先を確認してから開いてください。
                </p>

                <dl class="management-connection-summary">
                    <fieldset class="management-connection-scheme-field">
                        <legend>接続方式</legend>

                        <div class="management-connection-scheme-options">
                            <label>
                                <input
                                    type="radio"
                                    name="management-connection-scheme"
                                    value="http"
                                >
                                <span>HTTP</span>
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="management-connection-scheme"
                                    value="https"
                                    checked
                                >
                                <span>HTTPS</span>
                            </label>

                            <label>
                                <input
                                    type="radio"
                                    name="management-connection-scheme"
                                    value="ssh"
                                >
                                <span>SSH</span>
                            </label>
                        </div>
                    </fieldset>

                    <div>
                        <dt>機器名</dt>
                        <dd id="management-connection-device">
                            -
                        </dd>
                    </div>

                    <div>
                        <dt>IPアドレス</dt>
                        <dd id="management-connection-ip">
                            -
                        </dd>
                    </div>
                </dl>

                <label
                    class="management-connection-port-field"
                    for="management-connection-port"
                >
                    <span>ポート番号</span>

                    <input
                        id="management-connection-port"
                        type="text"
                        inputmode="numeric"
                        autocomplete="off"
                        aria-describedby="
                            management-connection-port-help
                            management-connection-port-error
                        "
                    >
                </label>

                <p
                    id="management-connection-port-help"
                    class="management-connection-help"
                >
                    空欄の場合はHTTPSの標準ポート443を使用します。
                </p>

                <p
                    id="management-connection-port-error"
                    class="management-connection-error"
                    role="alert"
                    aria-live="polite"
                    hidden
                ></p>

                <div class="management-connection-preview">
                    <span>接続先URL</span>
                    <code
                        id="management-connection-url"
                        aria-live="polite"
                    >
                        -
                    </code>
                </div>

                <p class="management-connection-preview-note">
                    HTTP/HTTPSは新しいタブ、SSHは端末の関連付けで開きます。
                </p>
            </div>

            <footer class="placement-manager-footer">
                <div>
                    <button
                        id="management-connection-ssh-help-btn"
                        type="button"
                        class="btn btn-tertiary btn-sm"
                        aria-haspopup="dialog"
                        aria-controls="management-ssh-help-popover"
                        aria-expanded="false"
                        hidden
                    >
                        ? 接続方法
                    </button>
                </div>

                <div>
                    <button
                        type="button"
                        class="btn btn-cancel"
                        id="close-management-connection-dialog-btn-2"
                    >
                        キャンセル
                    </button>

                    <button
                        id="management-connection-open-btn"
                        type="button"
                        class="btn btn-primary"
                    >
                        ブラウザで開く
                    </button>
                </div>
            </footer>
        </section>
    </div>

    <section id="management-ssh-help-popover" class="help-popover help-popover-wide"
        role="dialog" aria-labelledby="management-ssh-help-title" hidden>
        <header class="help-popover-header">
            <h2 id="management-ssh-help-title">SSH接続について</h2>
            <button type="button" class="modal-close-btn" aria-label="閉じる">×</button>
        </header>
        <div class="help-popover-content" tabindex="0">
            <ol>
                <li>SSH クライアント（例: Tera Term）をインストール。</li>
                <li>OS の設定で、<code>ssh://</code> を開くアプリにそのクライアントを指定。</li>
                <li>Netarium の機器情報に IP アドレス、管理接続方式「SSH」、管理ポートを設定。</li>
            </ol>
            <ul>
                <li>Netarium は <code>ssh://</code> でクライアントを起動します。ブラウザが外部アプリを開く許可を求める場合があります。</li>
                <li>ユーザー名・パスワード・秘密鍵などの認証情報は SSH クライアントに渡しません。</li>
            </ul>
        </div>
    </section>
