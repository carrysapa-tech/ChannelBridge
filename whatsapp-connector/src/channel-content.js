export function getChannelPost(message) {
  const content = message?.message || {};
  let text = content.conversation
    || content.extendedTextMessage?.text
    || content.imageMessage?.caption
    || content.videoMessage?.caption
    || content.documentMessage?.caption
    || content.audioMessage?.caption
    || '';
  const pollMessage = content.pollCreationMessageV6
    || content.pollCreationMessageV5
    || content.pollCreationMessageV3
    || content.pollCreationMessageV2
    || content.pollCreationMessage
    || content.pollCreationMessageV4?.message?.pollCreationMessageV6
    || content.pollCreationMessageV4?.message?.pollCreationMessageV5
    || content.pollCreationMessageV4?.message?.pollCreationMessageV3
    || content.pollCreationMessageV4?.message?.pollCreationMessageV2
    || content.pollCreationMessageV4?.message?.pollCreationMessage
    || (content.pollCreationMessageV4?.message?.name ? content.pollCreationMessageV4.message : null);
  let contentType = 'unsupported';
  let mediaType = null;
  let poll = null;
  if (content.imageMessage) {
    contentType = 'image';
    mediaType = 'imageMessage';
  } else if (content.videoMessage) {
    contentType = 'video';
    mediaType = 'videoMessage';
  } else if (text) {
    contentType = /https?:\/\/\S+/i.test(text) ? 'link' : 'text';
  }
  if (pollMessage) {
    text = String(pollMessage.name || '');
    mediaType = null;
    const isQuiz = pollMessage.pollType === 1
      || pollMessage.pollType === 'QUIZ'
      || pollMessage.correctAnswer != null;
    const isImagePoll = pollMessage.pollContentType === 2
      || pollMessage.pollContentType === 'IMAGE';
    const values = Array.isArray(pollMessage.options)
      ? pollMessage.options.map((option) => String(option?.optionName || ''))
      : [];
    if (isQuiz) {
      contentType = 'quiz';
    } else if (isImagePoll || !text.trim() || values.length < 2 || values.length > 12 || values.some((value) => !value.trim())) {
      contentType = 'unsupported';
    } else {
      contentType = 'poll';
      poll = {
        name: text,
        values,
        selectableCount: Number(pollMessage.selectableOptionsCount) || 0,
      };
    }
  }
  const key = message?.key || {};
  const rawTimestamp = message?.messageTimestamp;
  const timestamp = typeof rawTimestamp === 'number'
    ? Math.floor(rawTimestamp)
    : (typeof rawTimestamp === 'string' && /^\d+$/.test(rawTimestamp) ? Number(rawTimestamp) : Number(rawTimestamp?.toNumber?.() || 0));
  return {
    messageId: String(key.server_id || key.id || ''),
    timestamp,
    text: String(text || ''),
    contentType,
    mediaType,
    mediaMessage: mediaType ? content[mediaType] : null,
    poll,
  };
}
