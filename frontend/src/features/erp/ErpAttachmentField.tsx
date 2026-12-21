import React, { useState } from 'react';
import { FileAudio, FileDown, Paperclip, Upload, Video, X } from 'lucide-react';
import { erpService } from '../../services';

export const ERP_ATTACHMENT_ACCEPT = [
  '.pdf',
  'image/*',
  'audio/*',
  'video/*',
  '.mp3',
  '.wav',
  '.m4a',
  '.aac',
  '.ogg',
  '.oga',
  '.opus',
  '.flac',
  '.wma',
  '.amr',
  '.3gp',
  '.3g2',
  '.weba',
  '.aiff',
  '.aif',
  '.caf',
  '.ac3',
  '.mid',
  '.midi',
  '.mka',
  '.wv',
  '.spx',
  '.gsm',
  '.mp4',
  '.webm',
  '.mov',
  '.mkv',
  '.avi',
  '.m4v',
  '.wmv',
  '.mpeg',
  '.mpg',
  '.ogv',
  '.flv',
  '.ts',
  '.mts',
].join(',');

const AUDIO_EXTS = new Set([
  'mp3', 'wav', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'flac', 'wma',
  'amr', 'weba', 'aiff', 'aif', 'caf', 'ac3', 'mid', 'midi', 'mka', 'wv', 'spx', 'gsm',
]);

const VIDEO_EXTS = new Set(['mp4', 'webm', 'mov', 'mkv', 'avi', 'm4v', 'wmv', 'mpeg', 'mpg', 'ogv', 'flv', 'ts', 'mts', '3gp', '3g2']);

function getFileExt(name: string): string {
  const idx = name.lastIndexOf('.');
  return idx >= 0 ? name.slice(idx + 1).toLowerCase() : '';
}

interface ErpAttachmentFieldProps {
  attachFile: string;
  locked?: boolean;
  label?: string;
  onUpload: (file: File) => void;
  onClear?: () => void;
}

export const ErpAttachmentField: React.FC<ErpAttachmentFieldProps> = ({
  attachFile,
  locked = false,
  label = 'Click or drop to attach PDF, Image, or Recording',
  onUpload,
  onClear,
}) => {
  const [dragging, setDragging] = useState(false);

  const ext = getFileExt(attachFile);
  const isAudio = AUDIO_EXTS.has(ext);
  const isVideo = VIDEO_EXTS.has(ext);
  const viewUrl = attachFile ? erpService.attachmentDownloadUrl(attachFile, false) : '';
  const downloadUrl = attachFile ? erpService.attachmentDownloadUrl(attachFile, true) : '';

  const handleDrop = (e: React.DragEvent<HTMLLabelElement>) => {
    e.preventDefault();
    setDragging(false);
    if (locked) return;
    const f = e.dataTransfer.files?.[0];
    if (f) onUpload(f);
  };

  return (
    <div className="erp-field-stack" style={{ gap: 10 }}>
      {!locked && (
        <label
          className={`erp-upload-zone ${dragging ? 'is-dragging' : ''}`}
          onDragOver={(e) => {
            e.preventDefault();
            setDragging(true);
          }}
          onDragLeave={() => setDragging(false)}
          onDrop={handleDrop}
        >
          <Upload />
          <span>{label}</span>
          <span className="erp-upload-zone__hint">
            Supports PDF, Images, &amp; Recordings (MP3, WAV, M4A, AAC, OGG, Opus, FLAC, WebM, MP4, MOV, etc. · up to 100 MB)
          </span>
          <input
            type="file"
            accept={ERP_ATTACHMENT_ACCEPT}
            className="hidden"
            onChange={(e) => {
              const f = e.target.files?.[0];
              if (f) onUpload(f);
              e.target.value = '';
            }}
          />
        </label>
      )}

      {attachFile && (
        <div className="erp-attached-block">
          <div className="erp-attached-pill">
            {isAudio ? (
              <FileAudio className="w-3.5 h-3.5 shrink-0" />
            ) : isVideo ? (
              <Video className="w-3.5 h-3.5 shrink-0" />
            ) : (
              <Paperclip className="w-3.5 h-3.5 shrink-0" />
            )}
            <span className="truncate max-w-[260px]">
              {isAudio ? 'Recording:' : isVideo ? 'Video:' : 'Attached:'}{' '}
              <a
                className="cust-link"
                target="_blank"
                rel="noreferrer"
                href={viewUrl}
                title="Open attachment"
              >
                {attachFile}
              </a>
            </span>
            <a
              className="cust-link shrink-0"
              download={attachFile}
              href={downloadUrl}
              title="Download attachment"
              aria-label="Download attachment"
            >
              <FileDown className="w-3.5 h-3.5" />
            </a>
            {!locked && onClear && (
              <button
                type="button"
                onClick={onClear}
                className="erp-attached-remove"
                title="Remove attachment"
                aria-label="Remove attachment"
              >
                <X className="w-3.5 h-3.5" />
              </button>
            )}
          </div>

          {isAudio && (
            <audio
              controls
              preload="metadata"
              src={viewUrl}
              className="erp-media-player"
            >
              Your browser does not support inline audio playback.{' '}
              <a href={downloadUrl} download={attachFile}>
                Download recording
              </a>
              .
            </audio>
          )}

          {isVideo && (
            <video
              controls
              preload="metadata"
              src={viewUrl}
              className="erp-media-player erp-media-player--video"
            >
              Your browser does not support inline video playback.{' '}
              <a href={downloadUrl} download={attachFile}>
                Download video
              </a>
              .
            </video>
          )}
        </div>
      )}
    </div>
  );
};
