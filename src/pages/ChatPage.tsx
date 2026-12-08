import React, { useCallback, useEffect, useState } from 'react';
import { Send, Paperclip } from 'lucide-react';
import { apiGet, apiPostFormData, apiPostFormUrlEncoded } from '../lib/api';
import { useToast } from '../context/ToastContext';

export const ChatPage: React.FC = () => {
  const { notify } = useToast();
  const [users, setUsers] = useState<any[]>([]);
  const [selectedUser, setSelectedUser] = useState<any>(null);
  const [messages, setMessages] = useState<any[]>([]);
  const [text, setText] = useState('');
  const [attachment, setAttachment] = useState<File | null>(null);
  const [sending, setSending] = useState(false);

  const loadRoster = useCallback(() => {
    apiGet('/table_settings/get_users_unread_chat.php')
      .then((res) => {
        if (res?.success) setUsers(res.users || []);
      })
      .catch(() => {});
  }, []);

  const loadMessages = useCallback(async (uid: number) => {
    try {
      const res = await apiGet('/table_settings/fetch_convo.php', { user_id: uid });
      if (res?.success) {
        setMessages(res.messages || []);
      }
      await apiPostFormUrlEncoded('/table_settings/mark_as_read.php', { sender_id: uid }).catch(() => {});
      loadRoster();
    } catch {
      // ignore transient failures
    }
  }, [loadRoster]);

  useEffect(() => {
    loadRoster();
  }, [loadRoster]);

  useEffect(() => {
    if (!selectedUser) return;
    loadMessages(selectedUser.emp_id);
    const t = window.setInterval(() => loadMessages(selectedUser.emp_id), 8000);
    return () => window.clearInterval(t);
  }, [selectedUser, loadMessages]);

  const handleSend = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedUser || (!text.trim() && !attachment)) return;
    setSending(true);
    try {
      const fd = new FormData();
      fd.append('recipient', String(selectedUser.emp_id));
      fd.append('message', text.trim());
      if (attachment) fd.append('attachment', attachment);
      const res = await apiPostFormData<any>('/table_settings/send_message.php', fd);
      if (res?.success) {
        setText('');
        setAttachment(null);
        loadMessages(selectedUser.emp_id);
      } else {
        notify(res?.message || 'Unable to send message.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Message failed to send.', 'error');
    } finally {
      setSending(false);
    }
  };

  return (
    <div className="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden grid grid-cols-1 md:grid-cols-12 min-h-[70vh]">
      {/* Roster */}
      <div className="md:col-span-4 border-b md:border-b-0 md:border-r border-slate-200 flex flex-col">
        <div className="px-4 py-3 border-b border-slate-200 font-bold text-slate-900 text-sm">Team Directory</div>
        <div className="flex-1 overflow-y-auto divide-y divide-slate-100 max-h-[65vh]">
          {users.map((u) => (
            <button
              key={u.emp_id}
              type="button"
              onClick={() => setSelectedUser(u)}
              className={`w-full px-4 py-3 flex items-center justify-between text-left hover:bg-slate-50 transition ${
                selectedUser?.emp_id === u.emp_id ? 'bg-blue-50' : ''
              }`}
            >
              <div className="flex items-center gap-2.5 min-w-0">
                <img src={u.photo_url || '/img/userspic/default.png'} alt="" className="w-8 h-8 rounded-full object-cover border border-slate-200" />
                <span className="text-sm font-medium text-slate-900 truncate">{u.emp_name}</span>
              </div>
              {Number(u.unread_count) > 0 && (
                <span className="px-2 py-0.5 rounded-full bg-rose-600 text-white text-[11px] font-bold">{u.unread_count}</span>
              )}
            </button>
          ))}
        </div>
      </div>

      {/* Conversation */}
      <div className="md:col-span-8 flex flex-col">
        {!selectedUser ? (
          <div className="flex-1 flex items-center justify-center text-sm text-slate-400 p-8">
            Select a team member to start chatting
          </div>
        ) : (
          <>
            <div className="px-5 py-3 border-b border-slate-200 flex items-center gap-3 bg-slate-50">
              <img src={selectedUser.photo_url || '/img/userspic/default.png'} alt="" className="w-8 h-8 rounded-full object-cover" />
              <div className="font-bold text-slate-900 text-sm">{selectedUser.emp_name}</div>
            </div>
            <div className="flex-1 p-4 overflow-y-auto space-y-3 max-h-[54vh] bg-slate-50/40">
              {messages.map((m) => {
                const mine = Number(m.is_mine) === 1;
                return (
                  <div key={m.chat_id} className={`flex ${mine ? 'justify-end' : 'justify-start'}`}>
                    <div className={`max-w-[75%] rounded-2xl px-4 py-2.5 text-sm shadow-sm ${mine ? 'bg-brand-700 text-white' : 'bg-white border border-slate-200 text-slate-800'}`}>
                      {m.message && <div className="whitespace-pre-wrap">{m.message}</div>}
                      {m.file && (
                        <div className={`mt-1 text-xs underline ${mine ? 'text-blue-100' : 'text-brand-600'}`}>
                          Attachment: {m.file}
                        </div>
                      )}
                      <div className={`text-[10px] mt-1 ${mine ? 'text-blue-200' : 'text-slate-400'}`}>{m.date}</div>
                    </div>
                  </div>
                );
              })}
            </div>
            <form onSubmit={handleSend} className="p-3 border-t border-slate-200 bg-white flex items-center gap-2">
              <label className="p-2 rounded-xl border border-slate-200 text-slate-500 hover:bg-slate-50 cursor-pointer" title="Attach file">
                <Paperclip className="w-4 h-4" />
                <input type="file" className="hidden" onChange={(e) => setAttachment(e.target.files?.[0] || null)} />
              </label>
              <input
                type="text"
                value={text}
                onChange={(e) => setText(e.target.value)}
                placeholder={attachment ? `Attached: ${attachment.name}` : 'Write a message...'}
                className="flex-1 rounded-xl border border-slate-300 px-3 py-2 text-sm focus:border-brand-600 focus:outline-none"
              />
              <button type="submit" disabled={sending} className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold disabled:opacity-50">
                <Send className="w-3.5 h-3.5" /> Send
              </button>
            </form>
          </>
        )}
      </div>
    </div>
  );
};
