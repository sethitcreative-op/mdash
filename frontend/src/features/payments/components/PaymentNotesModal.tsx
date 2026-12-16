import React, { useCallback, useEffect, useState } from 'react';
import { MessageSquare, Send } from 'lucide-react';
import { paymentService } from '../../../services';
import { useToast } from '../../../context/ToastContext';
import { Modal } from '../../../components/Modal';
import type { PaymentRow } from '../../../types';
import { getInitials } from '../paymentHelpers';

interface PaymentNotesModalProps {
  pay: PaymentRow | null;
  onClose: () => void;
}

/** Activity thread modal for reading and appending internal notes on a payment profile. */
export const PaymentNotesModal: React.FC<PaymentNotesModalProps> = ({ pay, onClose }) => {
  const { notify } = useToast();
  const [notesList, setNotesList] = useState<any[]>([]);
  const [loading, setLoading] = useState(false);
  const [noteText, setNoteText] = useState('');
  const [submitting, setSubmitting] = useState(false);

  const loadNotes = useCallback(async (payId: number) => {
    setLoading(true);
    try {
      const res = await paymentService.getNotes(payId);
      setNotesList(Array.isArray(res?.notes) ? res.notes : []);
    } catch {
      setNotesList([]);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    setNoteText('');
    setNotesList([]);
    if (pay?.pay_id) {
      loadNotes(pay.pay_id);
    }
  }, [pay?.pay_id, loadNotes]);

  const handleAddNote = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!pay || !noteText.trim()) return;
    setSubmitting(true);
    try {
      const res = await paymentService.addNote(pay.pay_id, noteText.trim());
      if (res?.success || res?.status === 'success') {
        setNoteText('');
        await loadNotes(pay.pay_id);
        notify('Payment note saved.', 'success');
      } else {
        notify(res?.message || 'Unable to add note.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Error saving note.', 'error');
    } finally {
      setSubmitting(false);
    }
  };

  const titleLabel =
    pay?.customer_name ||
    (pay ? `${pay.customer_mop || ''} •••• ${pay.customer_cc_last4 || ''}`.trim() : '');

  return (
    <Modal
      open={Boolean(pay)}
      onClose={onClose}
      title={`Payment Notes — ${titleLabel}`}
      subtitle="Internal activity and payment remarks"
      icon={<MessageSquare />}
      tone="teal"
      size="md"
      footer={
        <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
          Close
        </button>
      }
    >
      <div>
        <div className="cust-modal-section-label">Activity thread</div>
        <div className="cust-notes-box erp-scroll-thin">
          {loading ? (
            <div className="pay-note-empty">
              <span>Loading notes…</span>
            </div>
          ) : !notesList.length ? (
            <div className="pay-note-empty">
              <span className="pay-note-empty__icon" aria-hidden="true">
                <MessageSquare className="w-5 h-5" />
              </span>
              <span>No notes found.</span>
            </div>
          ) : (
            <div className="pay-note-list">
              {notesList.map((n, idx) => {
                const author = n.user_name || n.created_by || 'System';
                const timestamp = n.date || n.created_at || '';
                return (
                  <div key={n.notes_id || n.id || idx} className="pay-note-item">
                    <span className="pay-note-avatar" aria-hidden="true">
                      {getInitials(author)}
                    </span>
                    <div className="pay-note-content">
                      <div className="pay-note-header">
                        <span className="pay-note-author">{author}</span>
                        <span className="pay-note-date">{timestamp}</span>
                      </div>
                      <p className="pay-note-body">{n.notes}</p>
                    </div>
                  </div>
                );
              })}
            </div>
          )}
        </div>

        <form onSubmit={handleAddNote} className="pay-note-form">
          <input
            type="text"
            value={noteText}
            onChange={(e) => setNoteText(e.target.value)}
            placeholder="Write payment note..."
            className="cust-input flex-1"
          />
          <button
            type="submit"
            disabled={submitting || !noteText.trim()}
            className="cust-btn cust-btn--primary"
          >
            <Send /> {submitting ? 'Saving...' : 'Add'}
          </button>
        </form>
      </div>
    </Modal>
  );
};
