import React, { useEffect, useRef, useState } from 'react';
import {
  Alert,
  Avatar,
  Badge,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Divider,
  Grid,
  IconButton,
  List,
  ListItemAvatar,
  ListItemButton,
  ListItemText,
  MenuItem,
  Stack,
  TextField,
  Tooltip,
  Typography,
} from '@mui/material';
import SendOutlinedIcon from '@mui/icons-material/SendOutlined';
import AddCommentOutlinedIcon from '@mui/icons-material/AddCommentOutlined';
import StarRoundedIcon from '@mui/icons-material/StarRounded';
import StarBorderRoundedIcon from '@mui/icons-material/StarBorderRounded';
import ArrowUpwardRoundedIcon from '@mui/icons-material/ArrowUpwardRounded';
import LockOutlinedIcon from '@mui/icons-material/LockOutlined';
import CheckCircleOutlineIcon from '@mui/icons-material/CheckCircleOutline';
import LockClockOutlinedIcon from '@mui/icons-material/LockClockOutlined';
import DoneAllIcon from '@mui/icons-material/DoneAll';
import LocalOfferOutlinedIcon from '@mui/icons-material/LocalOfferOutlined';
import TimerOutlinedIcon from '@mui/icons-material/TimerOutlined';
import { apiRequest, ApiResponsePayload } from '../api/client';
import { ChannelItem } from './ChannelsTab';

function fmtSec(sec?: number | null): string {
  if (sec === null || sec === undefined) return '—';
  const m = Math.floor(sec / 60);
  const s = sec % 60;
  return m > 0 ? `${m}m ${s}s` : `${s}s`;
}

export const InboxTab: React.FC<{ channels: ChannelItem[] }> = ({ channels }) => {
  const [conversations, setConversations] = useState<any[]>([]);
  const [tags, setTags] = useState<any[]>([]);
  const [agents, setAgents] = useState<any[]>([]);
  const [selected, setSelected] = useState<any>(null);
  const [messages, setMessages] = useState<any[]>([]);
  const [search, setSearch] = useState('');
  const [filter, setFilter] = useState('all');
  const [tagFilter, setTagFilter] = useState<string>('');
  const [sortBy, setSortBy] = useState<'lexorank' | 'recent'>('lexorank');

  const [replyType, setReplyType] = useState<'text' | 'template' | 'private_note' | 'offer_24h'>('text');
  const [replyText, setReplyText] = useState('');
  const [templateName, setTemplateName] = useState('notificacion_pedido_castor');
  const [feedback, setFeedback] = useState<ApiResponsePayload | null>(null);
  const [sending, setSending] = useState(false);

  const [newChatOpen, setNewChatOpen] = useState(false);
  const [newPhone, setNewPhone] = useState('');
  const [newName, setNewName] = useState('');
  const [newChannelId, setNewChannelId] = useState<number | ''>('');

  const bottomRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    if (channels.length > 0 && newChannelId === '') setNewChannelId(channels[0].id);
  }, [channels, newChannelId]);

  const loadMetaRefs = async () => {
    const [tRes, aRes] = await Promise.all([
      apiRequest<any>('/meta/tags'),
      apiRequest<any[]>('/meta/agents'),
    ]);
    if (tRes.success) setTags(tRes.data?.all || []);
    if (aRes.success && Array.isArray(aRes.data)) setAgents(aRes.data);
  };

  const loadConversations = async (q = search, f = filter, tId = tagFilter, s = sortBy) => {
    const params = new URLSearchParams({ filter: f, sort: s });
    if (q) params.set('q', q);
    if (tId) params.set('tag_id', tId);
    const res = await apiRequest<any>(`/meta/inbox/conversations?${params.toString()}`);
    if (res.success && res.data) {
      const list = res.data.conversations || [];
      setConversations(list);
      if (!selected && list.length > 0) setSelected(list[0]);
    }
  };

  const loadMessages = async (convId: number) => {
    const res = await apiRequest<any>(`/meta/inbox/conversations/${convId}/messages`);
    if (res.success && res.data) {
      setMessages(res.data.messages || []);
      if (res.data.conversation) setSelected(res.data.conversation);
    }
  };

  useEffect(() => {
    loadMetaRefs();
    loadConversations();
    const timer = window.setInterval(() => loadConversations(), 6000);
    return () => window.clearInterval(timer);
  }, []);

  useEffect(() => {
    loadConversations(search, filter, tagFilter, sortBy);
  }, [filter, tagFilter, sortBy]);

  useEffect(() => {
    if (selected?.id) loadMessages(selected.id);
  }, [selected?.id]);

  useEffect(() => {
    bottomRef.current?.scrollIntoView({ behavior: 'smooth' });
  }, [messages.length]);

  const handleToggleFavorite = async (e: React.MouseEvent, convId: number) => {
    e.stopPropagation();
    await apiRequest('/meta/favorites/toggle', {
      method: 'POST',
      body: JSON.stringify({ favorable_type: 'conversation', favorable_id: convId }),
    });
    loadConversations();
    if (selected?.id === convId) loadMessages(convId);
  };

  const handleMoveTopLexoRank = async (e: React.MouseEvent, conv: any) => {
    e.stopPropagation();
    const firstNonFav = conversations.find((c) => c.id !== conv.id);
    await apiRequest('/meta/order/move', {
      method: 'POST',
      body: JSON.stringify({
        orderable_type: 'conversation',
        orderable_id: conv.id,
        prev_rank: null,
        next_rank: firstNonFav?.user_lexo_rank || '0|hzzzzz:',
        group_key: 'inbox',
        scope: 'user',
      }),
    });
    loadConversations();
  };

  const handleToggleTag = async (tagId: number) => {
    if (!selected?.id) return;
    await apiRequest('/meta/tags/toggle', {
      method: 'POST',
      body: JSON.stringify({ tag_id: tagId, taggable_type: 'conversation', taggable_id: selected.id }),
    });
    loadMessages(selected.id);
    loadConversations();
  };

  const handlePatchConversation = async (patch: Record<string, any>) => {
    if (!selected?.id) return;
    const res = await apiRequest(`/meta/inbox/conversations/${selected.id}`, {
      method: 'PATCH',
      body: JSON.stringify(patch),
    });
    if (res.success) {
      loadMessages(selected.id);
      loadConversations();
    } else {
      setFeedback(res);
    }
  };

  const handleReply = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!selected?.id) return;
    setSending(true);
    setFeedback(null);

    let res: ApiResponsePayload;
    if (replyType === 'offer_24h') {
      res = await apiRequest('/meta/offers/send', {
        method: 'POST',
        body: JSON.stringify({
          conversation_id: selected.id,
          body: replyText,
          allow_paid_marketing_fallback: false,
        }),
      });
    } else {
      const payload =
        replyType === 'template'
          ? { type: 'template', template_name: templateName, language: 'es', parameters: [] }
          : { type: replyType, body: replyText };

      res = await apiRequest(`/meta/inbox/conversations/${selected.id}/reply`, {
        method: 'POST',
        body: JSON.stringify(payload),
      });
    }

    setSending(false);
    setFeedback(res);
    if (res.success) setReplyText('');
    loadMessages(selected.id);
    loadConversations();
  };

  const handleStartChat = async () => {
    if (!newChannelId || !newPhone) return;
    const res = await apiRequest<any>('/meta/inbox/start', {
      method: 'POST',
      body: JSON.stringify({ whatsapp_channel_id: newChannelId, contact_phone: newPhone, contact_name: newName || undefined }),
    });
    if (res.success && res.data) {
      setNewChatOpen(false);
      setNewPhone('');
      setNewName('');
      await loadConversations();
      setSelected(res.data);
    }
  };

  const selectedTagIds = new Set((selected?.tags || []).map((t: any) => t.id));

  return (
    <Stack spacing={2}>
      {/* Barra superior estilo Chatwoot */}
      <Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" spacing={1.5} alignItems={{ md: 'center' }}>
        <Stack direction="row" spacing={0.75} flexWrap="wrap" useFlexGap>
          {[
            { k: 'all', label: 'Todos' },
            { k: 'favorites', label: '⭐ Favoritos' },
            { k: 'mine', label: 'Mis Chats' },
            { k: 'unassigned', label: 'Sin asignar' },
            { k: 'open', label: 'Abiertos' },
            { k: 'resolved', label: 'Resueltos' },
          ].map((f) => (
            <Chip
              key={f.k}
              label={f.label}
              color={filter === f.k ? 'primary' : 'default'}
              variant={filter === f.k ? 'filled' : 'outlined'}
              onClick={() => setFilter(f.k)}
              size="small"
            />
          ))}
        </Stack>
        <Stack direction="row" spacing={1} alignItems="center">
          <TextField
            select
            size="small"
            label="Etiqueta"
            value={tagFilter}
            onChange={(e) => setTagFilter(e.target.value)}
            sx={{ minWidth: 145 }}
          >
            <MenuItem value="">Todas</MenuItem>
            {tags.map((t) => (
              <MenuItem key={t.id} value={String(t.id)}>
                {t.scope === 'personal' ? '🔒 ' : '🌐 '}
                {t.name}
              </MenuItem>
            ))}
          </TextField>
          <TextField
            select
            size="small"
            label="Orden"
            value={sortBy}
            onChange={(e) => setSortBy(e.target.value as 'lexorank' | 'recent')}
            sx={{ minWidth: 130 }}
          >
            <MenuItem value="lexorank">LexoRank</MenuItem>
            <MenuItem value="recent">Recientes</MenuItem>
          </TextField>
          <Button variant="contained" size="small" startIcon={<AddCommentOutlinedIcon />} onClick={() => setNewChatOpen(true)}>
            Nuevo
          </Button>
        </Stack>
      </Stack>

      {feedback && (
        <Alert severity={feedback.success ? 'success' : 'warning'} onClose={() => setFeedback(null)}>
          <strong>{feedback.success ? 'Enviado' : feedback.error_code}:</strong> {feedback.message}
        </Alert>
      )}

      {/* 3 Columnas estilo Chatwoot */}
      <Grid container spacing={2}>
        {/* COLUMNA 1: LISTA DE CONVERSACIONES */}
        <Grid size={{ xs: 12, lg: 3.5 }}>
          <Card sx={{ height: { xs: 'auto', lg: 600 }, display: 'flex', flexDirection: 'column' }}>
            <Box sx={{ p: 1.5 }}>
              <TextField
                fullWidth
                placeholder="Buscar contacto o texto..."
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value);
                  loadConversations(e.target.value);
                }}
              />
            </Box>
            <Divider />
            <List sx={{ flex: 1, overflowY: 'auto', py: 0 }}>
              {conversations.map((c) => (
                <ListItemButton
                  key={c.id}
                  selected={selected?.id === c.id}
                  onClick={() => setSelected(c)}
                  divider
                  sx={{ alignItems: 'flex-start', py: 1.25 }}
                >
                  <ListItemAvatar sx={{ minWidth: 46 }}>
                    <Badge badgeContent={c.unread_count} color="secondary">
                      <Avatar sx={{ width: 36, height: 36, bgcolor: c.is_favorite ? '#EA580C' : 'primary.main', fontSize: 14 }}>
                        {(c.contact_name || 'C').charAt(0).toUpperCase()}
                      </Avatar>
                    </Badge>
                  </ListItemAvatar>
                  <ListItemText
                    primary={
                      <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={0.5}>
                        <Typography variant="body2" fontWeight={700} noWrap sx={{ maxWidth: 135 }}>
                          {c.contact_name || c.contact_phone}
                        </Typography>
                        <Stack direction="row" spacing={0}>
                          <Tooltip title={c.is_favorite ? 'Quitar de tus favoritos' : 'Fijar en tus favoritos'}>
                            <IconButton size="small" onClick={(e) => handleToggleFavorite(e, c.id)} sx={{ p: 0.25 }}>
                              {c.is_favorite ? (
                                <StarRoundedIcon sx={{ fontSize: 18, color: '#F59E0B' }} />
                              ) : (
                                <StarBorderRoundedIcon sx={{ fontSize: 18, color: 'text.disabled' }} />
                              )}
                            </IconButton>
                          </Tooltip>
                          <Tooltip title="Subir al tope (LexoRank O(1))">
                            <IconButton size="small" onClick={(e) => handleMoveTopLexoRank(e, c)} sx={{ p: 0.25 }}>
                              <ArrowUpwardRoundedIcon sx={{ fontSize: 16 }} />
                            </IconButton>
                          </Tooltip>
                        </Stack>
                      </Stack>
                    }
                    secondary={
                      <Box>
                        <Typography variant="caption" color="text.secondary" noWrap display="block">
                          {c.last_message_preview || c.contact_phone}
                        </Typography>
                        <Stack direction="row" spacing={0.5} sx={{ mt: 0.5 }} flexWrap="wrap" useFlexGap>
                          <Chip
                            size="small"
                            label={c.sla_status === 'breached' ? 'SLA!' : 'SLA OK'}
                            color={c.sla_status === 'breached' ? 'error' : 'success'}
                            variant="outlined"
                            sx={{ height: 18, fontSize: 10 }}
                          />
                          {(c.tags || []).slice(0, 2).map((t: any) => (
                            <Chip
                              key={t.id}
                              size="small"
                              label={t.name}
                              sx={{ height: 18, fontSize: 10, bgcolor: t.color, color: '#fff' }}
                            />
                          ))}
                        </Stack>
                      </Box>
                    }
                  />
                </ListItemButton>
              ))}
              {conversations.length === 0 && (
                <Box sx={{ p: 3, textAlign: 'center' }}>
                  <Typography variant="caption" color="text.secondary">
                    Sin conversaciones en este filtro.
                  </Typography>
                </Box>
              )}
            </List>
          </Card>
        </Grid>

        {/* COLUMNA 2: HILO DE CHAT + NOTAS PRIVADAS */}
        <Grid size={{ xs: 12, lg: 5.5 }}>
          <Card sx={{ height: { xs: 540, lg: 600 }, display: 'flex', flexDirection: 'column' }}>
            {selected ? (
              <>
                <Box sx={{ p: 1.75, bgcolor: '#F8FAFC', borderBottom: '1px solid rgba(15,23,42,0.08)' }}>
                  <Stack direction="row" justifyContent="space-between" alignItems="center" flexWrap="wrap" gap={1}>
                    <Box>
                      <Typography variant="subtitle1" fontWeight={700} lineHeight={1.2}>
                        {selected.contact_name || selected.contact_phone}
                      </Typography>
                      <Typography variant="caption" color="text.secondary">
                        +{selected.contact_phone} · UID: {String(selected.uid || '').slice(0, 8)}
                      </Typography>
                    </Box>
                    <Chip
                      icon={selected.window_24h_open ? <CheckCircleOutlineIcon /> : <LockClockOutlinedIcon />}
                      label={
                        selected.window_24h_open
                          ? `23h50m Segura: ${selected.window_24h_human_remaining || 'Abierta'}`
                          : 'Ventana Cerrada · Cost-Guard'
                      }
                      color={selected.window_24h_open ? 'success' : 'warning'}
                      size="small"
                    />
                  </Stack>
                </Box>

                <Box sx={{ flex: 1, overflowY: 'auto', p: 2, bgcolor: '#ECE5DD', display: 'flex', flexDirection: 'column', gap: 1.25 }}>
                  {messages.map((m) => {
                    const isPrivate = Boolean(m.is_private_note);
                    const isOut = m.direction === 'outbound';
                    return (
                      <Box
                        key={m.id}
                        sx={{
                          alignSelf: isPrivate ? 'center' : isOut ? 'flex-end' : 'flex-start',
                          maxWidth: isPrivate ? '92%' : '82%',
                          bgcolor: isPrivate ? '#FEF9C3' : isOut ? '#DCF8C6' : '#FFFFFF',
                          border: isPrivate ? '1px solid #FDE047' : 'none',
                          borderRadius: 2.5,
                          px: 1.75,
                          py: 1.1,
                          boxShadow: '0 1px 3px rgba(0,0,0,0.07)',
                        }}
                      >
                        {isPrivate && (
                          <Stack direction="row" spacing={0.5} alignItems="center" sx={{ mb: 0.4 }}>
                            <LockOutlinedIcon sx={{ fontSize: 13, color: '#854D0E' }} />
                            <Typography variant="caption" fontWeight={700} color="#854D0E">
                              Nota Privada ({m.sender?.name || 'Equipo'})
                            </Typography>
                          </Stack>
                        )}
                        {m.media_r2_key && (
                          <Chip size="small" label={`R2 Media: ${m.media_mime || m.type}`} color="primary" variant="outlined" sx={{ mb: 0.5 }} />
                        )}
                        <Typography variant="body2" sx={{ whiteSpace: 'pre-wrap' }}>
                          {m.body}
                        </Typography>
                        <Stack direction="row" spacing={0.75} justifyContent="flex-end" alignItems="center" sx={{ mt: 0.4 }}>
                          {m.response_time_seconds && (
                            <Typography variant="caption" color="primary.main" fontSize={10}>
                              ⏱ {fmtSec(m.response_time_seconds)}
                            </Typography>
                          )}
                          <Typography variant="caption" color={m.delivery_status === 'failed' ? 'error' : 'text.secondary'} fontSize={10}>
                            {m.delivery_status}
                          </Typography>
                          {isOut && !isPrivate && m.delivery_status !== 'failed' && <DoneAllIcon sx={{ fontSize: 13, color: '#0284C7' }} />}
                        </Stack>
                      </Box>
                    );
                  })}
                  <div ref={bottomRef} />
                </Box>

                <Box
                  component="form"
                  onSubmit={handleReply}
                  sx={{
                    p: 1.5,
                    bgcolor: replyType === 'private_note' ? '#FEFCE8' : '#FFFFFF',
                    borderTop: '1px solid rgba(15,23,42,0.08)',
                  }}
                >
                  <Stack direction="row" spacing={0.75} sx={{ mb: 1 }} flexWrap="wrap" useFlexGap>
                    <Chip
                      size="small"
                      label="Texto WhatsApp"
                      color={replyType === 'text' ? 'primary' : 'default'}
                      onClick={() => setReplyType('text')}
                    />
                    <Chip
                      size="small"
                      label="🎁 Oferta Ahorro ($0)"
                      color={replyType === 'offer_24h' ? 'success' : 'default'}
                      onClick={() => setReplyType('offer_24h')}
                    />
                    <Chip
                      size="small"
                      label="Plantilla"
                      color={replyType === 'template' ? 'primary' : 'default'}
                      onClick={() => setReplyType('template')}
                    />
                    <Chip
                      size="small"
                      icon={<LockOutlinedIcon sx={{ fontSize: 14 }} />}
                      label="Nota Privada"
                      color={replyType === 'private_note' ? 'warning' : 'default'}
                      onClick={() => setReplyType('private_note')}
                    />
                  </Stack>
                  <Stack direction="row" spacing={1}>
                    {replyType === 'template' ? (
                      <TextField
                        fullWidth
                        placeholder="Nombre plantilla aprobada..."
                        value={templateName}
                        onChange={(e) => setTemplateName(e.target.value)}
                        required
                      />
                    ) : (
                      <TextField
                        fullWidth
                        placeholder={
                          replyType === 'private_note'
                            ? 'Escribe una nota interna (no se envía al cliente)...'
                            : 'Escribe respuesta para WhatsApp...'
                        }
                        value={replyText}
                        onChange={(e) => setReplyText(e.target.value)}
                        required
                      />
                    )}
                    <Button
                      type="submit"
                      variant="contained"
                      color={replyType === 'private_note' ? 'warning' : 'primary'}
                      disabled={sending}
                      endIcon={<SendOutlinedIcon />}
                    >
                      {replyType === 'private_note' ? 'Guardar' : 'Enviar'}
                    </Button>
                  </Stack>
                </Box>
              </>
            ) : (
              <CardContent sx={{ m: 'auto' }}>
                <Typography color="text.secondary">Selecciona una conversación.</Typography>
              </CardContent>
            )}
          </Card>
        </Grid>

        {/* COLUMNA 3: CONTEXTO CHATWOOT (AGENTE, ESTADO, ETIQUETAS, SLA) */}
        <Grid size={{ xs: 12, lg: 3 }}>
          <Card sx={{ height: { xs: 'auto', lg: 600 }, overflowY: 'auto' }}>
            <CardContent sx={{ p: 2 }}>
              {selected ? (
                <Stack spacing={2}>
                  <Typography variant="subtitle2" fontWeight={700}>
                    Detalles de Conversación
                  </Typography>
                  <TextField
                    select
                    label="Estado"
                    value={selected.status || 'open'}
                    onChange={(e) => handlePatchConversation({ status: e.target.value })}
                    fullWidth
                  >
                    <MenuItem value="open">Abierta (Open)</MenuItem>
                    <MenuItem value="pending">Pendiente (Pending)</MenuItem>
                    <MenuItem value="resolved">Resuelta (Resolved)</MenuItem>
                    <MenuItem value="snoozed">Pospuesta (Snoozed)</MenuItem>
                  </TextField>

                  <TextField
                    select
                    label="Prioridad"
                    value={selected.priority || 'normal'}
                    onChange={(e) => handlePatchConversation({ priority: e.target.value })}
                    fullWidth
                  >
                    <MenuItem value="low">Baja</MenuItem>
                    <MenuItem value="normal">Normal</MenuItem>
                    <MenuItem value="high">Alta</MenuItem>
                    <MenuItem value="urgent">Urgente</MenuItem>
                  </TextField>

                  <TextField
                    select
                    label="Agente Asignado"
                    value={selected.assigned_user_id || ''}
                    onChange={(e) => handlePatchConversation({ assigned_user_id: e.target.value ? Number(e.target.value) : null })}
                    fullWidth
                  >
                    <MenuItem value="">Sin asignar</MenuItem>
                    {agents.map((a) => (
                      <MenuItem key={a.id} value={a.id}>
                        {a.name}
                      </MenuItem>
                    ))}
                  </TextField>

                  <Divider />

                  {/* Etiquetas Globales y Personales */}
                  <Box>
                    <Stack direction="row" spacing={0.75} alignItems="center" sx={{ mb: 1 }}>
                      <LocalOfferOutlinedIcon fontSize="small" color="primary" />
                      <Typography variant="subtitle2" fontWeight={700}>
                        Etiquetas (Globales y Tuyas)
                      </Typography>
                    </Stack>
                    <Stack direction="row" spacing={0.75} flexWrap="wrap" useFlexGap>
                      {tags.map((t) => {
                        const active = selectedTagIds.has(t.id);
                        return (
                          <Chip
                            key={t.id}
                            size="small"
                            label={`${t.scope === 'personal' ? '🔒 ' : ''}${t.name}`}
                            onClick={() => handleToggleTag(t.id)}
                            sx={{
                              bgcolor: active ? t.color : 'transparent',
                              color: active ? '#FFFFFF' : 'text.primary',
                              border: `1px solid ${t.color}`,
                            }}
                          />
                        );
                      })}
                    </Stack>
                  </Box>

                  <Divider />

                  {/* Tarjeta SLA al Segundo */}
                  <Box sx={{ p: 1.5, borderRadius: 2.5, bgcolor: '#F8FAFC', border: '1px solid rgba(15,23,42,0.08)' }}>
                    <Stack direction="row" spacing={0.75} alignItems="center" sx={{ mb: 1 }}>
                      <TimerOutlinedIcon fontSize="small" color="secondary" />
                      <Typography variant="subtitle2" fontWeight={700}>
                        Métricas SLA (al segundo)
                      </Typography>
                    </Stack>
                    <Stack spacing={0.6}>
                      <Typography variant="caption">
                        Estado SLA:{' '}
                        <Chip
                          size="small"
                          label={(selected.sla_status || 'ok').toUpperCase()}
                          color={selected.sla_status === 'breached' ? 'error' : 'success'}
                          sx={{ height: 18, fontSize: 10 }}
                        />
                      </Typography>
                      <Typography variant="caption">
                        1ra Respuesta: <strong>{fmtSec(selected.first_response_time_seconds)}</strong>
                      </Typography>
                      <Typography variant="caption">
                        Promedio Respuesta: <strong>{fmtSec(selected.avg_response_time_seconds)}</strong>
                      </Typography>
                      <Typography variant="caption">
                        Resolución: <strong>{fmtSec(selected.resolution_time_seconds)}</strong>
                      </Typography>
                      <Typography variant="caption" color="text.secondary">
                        Meta 1ra Resp.: {fmtSec(selected.sla_policy?.first_response_target_seconds ?? 300)}
                      </Typography>
                    </Stack>
                  </Box>
                </Stack>
              ) : (
                <Typography variant="caption" color="text.secondary">
                  Selecciona un chat para gestionar SLA, agente y etiquetas.
                </Typography>
              )}
            </CardContent>
          </Card>
        </Grid>
      </Grid>

      <Dialog open={newChatOpen} onClose={() => setNewChatOpen(false)} fullWidth maxWidth="xs">
        <DialogTitle>Iniciar Conversación</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ mt: 1 }}>
            <TextField select label="Canal" value={newChannelId} onChange={(e) => setNewChannelId(Number(e.target.value))} fullWidth>
              {channels.map((c) => (
                <MenuItem key={c.id} value={c.id}>
                  {c.business_name}
                </MenuItem>
              ))}
            </TextField>
            <TextField label="Teléfono (ej. 593984407038)" value={newPhone} onChange={(e) => setNewPhone(e.target.value)} fullWidth />
            <TextField label="Nombre" value={newName} onChange={(e) => setNewName(e.target.value)} fullWidth />
          </Stack>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2 }}>
          <Button onClick={() => setNewChatOpen(false)}>Cancelar</Button>
          <Button variant="contained" onClick={handleStartChat}>
            Crear
          </Button>
        </DialogActions>
      </Dialog>
    </Stack>
  );
};
