<div class="sm-page" data-staff-messaging>
    <div id="sm-live-status" class="sm-live-status" role="status"></div>
    <div id="sm-error" class="alert alert-danger sm-error" role="alert" hidden></div>
    <div class="sm-workspace">
        <aside class="sm-sidebar" aria-label="Staff and conversations">
            <div class="sm-controls">
                <div class="sm-toolbar">
                    <h2 id="sm-list-title">Chats</h2>
                    <button type="button" id="sm-start" class="sm-new">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 5H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-7M17 4l3 3M9 15l1-4 9-9 3 3-9 9z"/></svg>
                        <span id="sm-start-label">New message</span>
                    </button>
                </div>
                <label class="sm-search">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="10" cy="10" r="6.5"/><path d="m15 15 6 6"/></svg>
                    <input type="search" id="sm-staff-search" aria-label="Search chats" placeholder="Search chats" maxlength="100" autocomplete="off">
                </label>
                <div class="sm-filters" role="group" aria-label="Conversation filters">
                    <button type="button" data-view="all" aria-pressed="true">All</button>
                    <button type="button" data-view="unread" aria-pressed="false">Unread</button>
                    @if ($archives)
                        <button type="button" data-view="archived" aria-pressed="false" id="sm-archived" data-url="{{ route('notifications.archive') }}">Archived</button>
                    @endif
                </div>
            </div>
            <div id="sm-list" class="sm-conversation-list" aria-label="Conversations"></div>
            <p id="sm-list-status" class="sm-list-status" role="status">Loading conversations…</p>
            <button type="button" id="sm-more-list" class="btn btn-sm btn-outline-primary sm-more" hidden>Load more</button>
        </aside>

        <section class="sm-chat" aria-label="Selected conversation">
            <header class="sm-chat-heading">
                <button type="button" id="sm-back" class="sm-back" aria-label="Back to chats">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M20 12H4m7-7-7 7 7 7"/></svg>
                </button>
                <span class="sm-avatar" id="sm-chat-avatar" aria-hidden="true"></span>
                <div class="sm-contact">
                    <h2 id="sm-chat-title"></h2>
                    <p id="sm-chat-subtitle" hidden></p>
                </div>
            </header>
            <div id="sm-empty" class="sm-empty">
                <svg aria-hidden="true" viewBox="0 0 200 148" width="176" height="130">
                    <circle cx="100" cy="74" r="70" fill="#e4effa"/>
                    <path d="M43 32h76a13 13 0 0 1 13 13v35a13 13 0 0 1-13 13H64l-25 17 4-17a13 13 0 0 1-13-13V45a13 13 0 0 1 13-13" fill="white" stroke="#a7c7e4" stroke-width="2"/>
                    <path d="M50 52h54M50 64h31" fill="none" stroke="#b1cce4" stroke-width="5" stroke-linecap="round"/>
                    <path d="M99 68h58a13 13 0 0 1 13 13v23a13 13 0 0 1-13 13h-2l4 14-21-14H99a13 13 0 0 1-13-13V81a13 13 0 0 1 13-13" fill="#206da9"/>
                    <g fill="#fff"><circle cx="112" cy="93" r="4"/><circle cx="128" cy="93" r="4"/><circle cx="144" cy="93" r="4"/></g>
                </svg>
                <h2>Staff messages</h2>
                <p>Select a chat or start a conversation with a colleague.</p>
            </div>
            <div id="sm-history" class="sm-history" hidden>
                <button type="button" id="sm-older" class="btn btn-sm btn-outline-primary sm-more" hidden>Load earlier messages</button>
                <ol id="sm-messages" class="sm-messages" aria-label="Message history"></ol>
                <p id="sm-history-status" class="sm-list-status" role="status"></p>
            </div>
            <form id="sm-compose" class="sm-compose" data-file-max="{{ $uploadLimits['file'] }}" data-upload-max="{{ $uploadLimits['total'] }}" data-upload-count="{{ $uploadLimits['count'] }}" hidden>
                <label class="visually-hidden" for="sm-body">Message</label>
                <input type="file" id="sm-files" accept=".pdf,.docx,.xlsx,.jpg,.jpeg,.png" multiple hidden>
                <ul id="sm-draft-files" class="sm-draft-files" aria-label="Selected attachments" hidden></ul>
                <div class="sm-compose-input">
                    <button type="button" class="btn btn-sm btn-outline-primary sm-attach-icon" id="sm-attach" aria-label="Attach documents or images" title="Attach PDF, Word, Excel, JPEG or PNG">
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m20.8 11.6-8.6 8.6a5 5 0 0 1-7.1-7.1l9.2-9.2a3.5 3.5 0 0 1 5 5l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/></svg>
                    </button>
                    <textarea class="form-control form-control-sm" id="sm-body" rows="1" maxlength="5000" placeholder="Write a message" aria-describedby="sm-compose-hint"></textarea>
                    <button type="submit" class="btn btn-sm btn-primary sm-send-icon" id="sm-send" aria-label="Send message" title="Send message">
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m22 2-7 20-4-9-9-4 20-7Z M22 2 11 13"/></svg>
                    </button>
                </div>
                <p id="sm-compose-hint" class="visually-hidden">Enter to send · Shift + Enter for a new line</p>
            </form>
        </section>
    </div>
</div>
