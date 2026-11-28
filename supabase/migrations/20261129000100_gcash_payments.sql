-- GCash (e-wallet) payments. The station uploads its GCash QR code. At checkout the customer pays that QR, then sends
-- the GCash reference number and a screenshot with the order. The station checks its GCash app and verifies the
-- payment before it starts preparing. Riders and the pickup counter collect no cash for these orders.
-- Images are stored as data URLs: the browser shrinks screenshots first, and the database caps each one at about 2 MB.
-- Requires 20261122000600_email_outbox_fixes.sql. Paste the whole file into the Supabase SQL Editor.
begin;

alter table public.orders add column if not exists payment_method text not null default 'cash' check (payment_method in ('cash','gcash'));

create or replace function private.image_data(v text) returns boolean language sql immutable set search_path = '' as $$
 select coalesce(v, '') ~ '^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/]+=*$' and length(v) <= 2800000
$$;

create table if not exists public.station_gcash (
 station_id uuid primary key references public.stations(id),
 qr_image text not null check (private.image_data(qr_image)),
 updated_by uuid not null references auth.users(id), updated_at timestamptz not null default now());

create table if not exists public.gcash_proofs (
 order_id uuid primary key, station_id uuid not null,
 reference text not null check (reference ~ '^[A-Z0-9]{6,30}$'),
 proof_image text not null check (private.image_data(proof_image)),
 created_at timestamptz not null default now(),
 foreign key (order_id, station_id) references public.orders(id, station_id));

alter table public.station_gcash enable row level security;
alter table public.gcash_proofs enable row level security;
revoke all on public.station_gcash, public.gcash_proofs from public, anon, authenticated;
grant select on public.station_gcash, public.gcash_proofs to authenticated;
-- Customers see the QR of any station they can see; only the station's admins see payment screenshots.
create policy station_gcash_read on public.station_gcash for select to authenticated using (exists (select 1 from public.stations s where s.id = station_id));
create policy gcash_proofs_read on public.gcash_proofs for select to authenticated using (private.station_admin(station_id));

-- Feature [GCash payment]: Saves (or, with a null image, removes) the station's GCash QR. No QR means cash only.
create or replace function public.save_station_gcash(p_station_id uuid, p_qr_image text, p_request_key uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare r jsonb; payload jsonb := jsonb_build_object('qr_md5', md5(coalesce(p_qr_image, '')));
begin
 perform private.owner_guard(p_station_id);
 r := private.replay(p_station_id::text, 'save_station_gcash', p_request_key, payload);
 if r is not null then return r; end if;
 if p_qr_image is null then
  delete from public.station_gcash where station_id = p_station_id;
 elsif not private.image_data(p_qr_image) then
  return private.envelope('{}', 'validation', jsonb_build_object('qr_image', 'Upload the GCash QR as a JPG, PNG or WebP image up to 2 MB.'));
 else
  insert into public.station_gcash(station_id, qr_image, updated_by) values (p_station_id, p_qr_image, auth.uid())
  on conflict (station_id) do update set qr_image = excluded.qr_image, updated_by = excluded.updated_by, updated_at = now();
 end if;
 insert into public.station_audit_events(station_id, actor_id, action, request_key, after_values)
 values (p_station_id, auth.uid(), 'save_station_gcash', p_request_key, payload || jsonb_build_object('accepts_gcash', p_qr_image is not null));
 return private.remember(p_station_id::text, 'save_station_gcash', p_request_key, payload,
  private.envelope(jsonb_build_object('station_id', p_station_id, 'accepts_gcash', p_qr_image is not null)));
end $$;

-- Feature [GCash payment]: The owner found the payment in the station's GCash app: record it as a verified payment.
create or replace function public.verify_gcash_payment(p_order_id uuid, p_expected_version int, p_request_key uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare o public.orders; g public.gcash_proofs; r jsonb; payload jsonb := jsonb_build_object('order_id', p_order_id, 'expected_version', p_expected_version); pid uuid;
begin
 select * into o from public.orders where id = p_order_id;
 if not found or not private.station_admin(o.station_id) then raise exception 'Order access denied.' using errcode = '42501'; end if;
 r := private.replay(o.station_id::text, 'verify_gcash_payment', p_request_key, payload);
 if r is not null then return r; end if;
 perform private.owner_guard(o.station_id);
 select * into o from public.orders where id = p_order_id for update;
 if o.version is distinct from p_expected_version then return private.envelope(jsonb_build_object('version', o.version), 'stale_version'); end if;
 select * into g from public.gcash_proofs where order_id = o.id;
 if not found or o.payment_method <> 'gcash' or o.status = 'cancelled' then
  return private.envelope('{}', 'invalid_transition', jsonb_build_object('order', 'Only an open GCash order can be verified.'));
 end if;
 if exists (select 1 from public.payments where order_id = o.id) then
  return private.envelope('{}', 'invalid_transition', jsonb_build_object('order', 'This GCash payment is already verified.'));
 end if;
 insert into public.payments(station_id, order_id, applied_centavos, tendered_centavos, change_centavos, expected_empties, collected_by, request_key,
  state, verified_by, verified_at, verify_note)
 values (o.station_id, o.id, o.total_centavos, o.total_centavos, 0, coalesce(o.expected_empties, 0), auth.uid(), p_request_key,
  'verified', auth.uid(), now(), 'GCash reference ' || g.reference) returning id into pid;
 insert into public.station_audit_events(station_id, actor_id, action, entity_id, request_key, after_values)
 values (o.station_id, auth.uid(), 'verify_payment', pid, p_request_key, jsonb_build_object('applied_centavos', o.total_centavos, 'source', 'gcash', 'reference', g.reference));
 return private.remember(o.station_id::text, 'verify_gcash_payment', p_request_key, payload,
  private.envelope(jsonb_build_object('order_id', o.id, 'payment_id', pid, 'state', 'verified')));
end $$;

-- Replaces 20261120000200: a GCash order waits until its payment is verified.
create or replace function public.start_preparation(p_order_id uuid, p_expected_version int, p_request_key uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
begin
 if exists (select 1 from public.orders o where o.id = p_order_id and o.payment_method = 'gcash' and private.station_admin(o.station_id)
   and not exists (select 1 from public.payments p where p.order_id = o.id)) then
  return private.envelope('{}', 'payment_unverified', jsonb_build_object('order', 'Verify the GCash payment first.'));
 end if;
 return private.order_step(p_order_id, p_expected_version, p_request_key, 'start_preparation', array['pending','confirmed'], 'preparing');
end $$;

-- Replaces 20261120000200: queue rows also say how the customer pays.
create or replace function private.queue_rows(sid uuid, statuses text[], ful text, t timestamptz) returns jsonb language sql stable security definer set search_path = '' as $$
 select coalesce(jsonb_agg(r.j order by (r.score->>'p')::int desc, r.queued_at nulls last, r.created_at, r.id), '[]') from (
  select o.id, o.queued_at, o.created_at, sc.score, jsonb_build_object('id', o.id, 'order_no', coalesce(o.order_no, upper(left(o.id::text, 8))), 'status', o.status,
   'fulfillment', o.fulfillment, 'version', o.version, 'customer_id', o.customer_id, 'customer_name', o.contact_name, 'contact_phone', o.contact_phone,
   'barangay', o.address_barangay, 'barangay_id', o.address_barangay_id, 'address_text', o.address_text, 'total_units', o.total_units, 'load_units', o.load_units,
   'total_centavos', o.total_centavos, 'schedule_mode', o.schedule_mode, 'requested_at', o.requested_at, 'queued_at', o.queued_at, 'created_at', o.created_at,
   'redispatch_paused', o.redispatch_paused, 'note', o.note, 'score', sc.score, 'classification', coalesce(cp.classification, 'household'), 'payment_method', o.payment_method,
   'overdue', (sc.score->>'waited_minutes')::int > cfg.overdue_minutes or (o.schedule_mode = 'scheduled' and o.requested_at < t and o.status in ('confirmed','preparing','ready')),
   'due', o.schedule_mode is distinct from 'scheduled' or o.requested_at <= t + make_interval(mins => cfg.urgency_immediate_minutes)) j
  from public.orders o join public.station_settings cfg on cfg.station_id = o.station_id
  left join public.customer_station_profiles cp on cp.station_id = o.station_id and cp.customer_id = o.customer_id
  cross join lateral private.score(o, cfg, cp.classification = 'institution', t) as sc(score)
  where o.station_id = sid and o.status = any(statuses) and (ful is null or o.fulfillment = ful)) r
$$;

-- Replaces 20261120000100: takes payment_method 'gcash' with gcash_reference and gcash_proof (a screenshot data URL).
-- Only a digest of the payload is kept for retries, so the screenshot is stored once, in gcash_proofs.
create or replace function public.submit_order(p_station_id uuid, p_payload jsonb, p_request_key uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare r jsonb; q jsonb; d jsonb; dl jsonb; fp text; orig public.orders; st text; n bigint; no text; oid uuid; v int; dup_minutes int;
 pay text := coalesce(p_payload->>'payment_method', 'cash'); ref text := upper(coalesce(p_payload->>'gcash_reference', ''));
begin
 perform private.customer_guard();
 r := private.replay(p_station_id::text, 'submit_order', p_request_key, p_payload);
 if r is not null then return r; end if;
 if pay not in ('cash','gcash') then return private.envelope('{}', 'validation', jsonb_build_object('payment', 'Choose cash or GCash.')); end if;
 if pay = 'gcash' then
  if not exists (select 1 from public.station_gcash where station_id = p_station_id) then
   return private.envelope('{}', 'validation', jsonb_build_object('payment', 'This station does not take GCash right now. Choose cash.'));
  end if;
  if ref !~ '^[A-Z0-9]{6,30}$' then return private.envelope('{}', 'validation', jsonb_build_object('gcash_reference', 'Enter the reference number from your GCash receipt.')); end if;
  if not private.image_data(p_payload->>'gcash_proof') then
   return private.envelope('{}', 'validation', jsonb_build_object('gcash_proof', 'Upload a screenshot of your GCash payment (JPG, PNG or WebP, up to 2 MB).'));
  end if;
 end if;
 -- Shared locks: closures and schedule changes (which lock these rows for update) serialize with submissions.
 perform 1 from public.stations where id = p_station_id for share;
 perform 1 from public.station_availability where station_id = p_station_id for share;
 q := private.price_order(p_station_id, auth.uid(), p_payload - array['payment_method','gcash_reference','gcash_proof'], now());
 if not (q->>'ok')::boolean then return q; end if;
 d := q->'data'; dl := d->'delivery';
 fp := md5(concat_ws('|', d->>'fulfillment', coalesce(dl->>'address_id', '-'), case when d->>'schedule' = 'asap' then 'asap' else d->>'requested_at' end,
  (select string_agg((i->>'product_id') || 'x' || (i->>'quantity'), ',' order by i->>'product_id') from jsonb_array_elements(d->'items') i)));
 perform pg_advisory_xact_lock(hashtextextended('dup:' || p_station_id || ':' || auth.uid() || ':' || fp, 0));
 select duplicate_minutes into dup_minutes from public.station_settings where station_id = p_station_id;
 select * into orig from public.orders where station_id = p_station_id and customer_id = auth.uid() and fingerprint = fp
  and status in ('on_hold','scheduled','confirmed','preparing','ready','out_for_delivery') and created_at >= now() - make_interval(mins => dup_minutes)
 order by created_at limit 1;
 st := case when orig.id is not null then 'on_hold' else d->>'initial_status' end;
 r := private.insert_order(p_station_id, auth.uid(), d, st, p_request_key, orig.id, fp, case when st = 'on_hold' then 'Possible repeat of ' || orig.order_no end);
 oid := (r->>'order_id')::uuid; no := r->>'order_no'; v := (r->>'version')::int;
 if pay = 'gcash' then
  update public.orders set payment_method = 'gcash' where id = oid;
  insert into public.gcash_proofs(order_id, station_id, reference, proof_image) values (oid, p_station_id, ref, p_payload->>'gcash_proof');
 end if;
 if st = 'on_hold' then
  perform private.notify(p_station_id, auth.uid(), 'order:' || oid || ':' || v, 'order_on_hold', oid, 'Please confirm order ' || no,
   'It matches order ' || orig.order_no || '. Confirm it if you want another, or cancel it.');
 else
  perform private.notify_station(p_station_id, 'order:' || oid || ':new', 'order_new', oid,
   case when st = 'scheduled' then 'New scheduled order ' else 'New order ' end || no,
   format('%s item(s), %s, %s.', d->>'total_units', d->>'fulfillment', case when d->>'schedule' = 'asap' then 'as soon as possible' else 'scheduled' end)
   || case when pay = 'gcash' then ' Paid by GCash: verify the payment.' else '' end);
 end if;
 r := private.envelope(jsonb_build_object('order_id', oid, 'order_no', no, 'status', st, 'version', v, 'total_centavos', (d->>'total_centavos')::bigint,
  'duplicate_of', orig.id, 'duplicate_order_no', orig.order_no));
 return private.remember(p_station_id::text, 'submit_order', p_request_key, p_payload, r);
end $$;

-- Replaces 20261120000200: the rider collects nothing for a GCash order (amount due 0).
create or replace function public.get_trip(p_trip_id uuid) returns jsonb language plpgsql stable security definer set search_path = '' as $$
declare tr public.delivery_trips; owner boolean;
begin
 if auth.uid() is null or private.has_role('super_admin') then raise exception 'Trip access denied.' using errcode = '42501'; end if;
 if p_trip_id is null then
  perform private.rider_guard();
  select * into tr from public.delivery_trips where rider_user_id = auth.uid() and status = 'active' limit 1;
  if not found then return private.envelope(jsonb_build_object('trip', null)); end if;
 else
  select * into tr from public.delivery_trips where id = p_trip_id;
  if not found then raise exception 'Trip access denied.' using errcode = '42501'; end if;
 end if;
 owner := private.station_admin(tr.station_id);
 if not owner and not (tr.rider_user_id = auth.uid() and private.has_role('rider')) then raise exception 'Trip access denied.' using errcode = '42501'; end if;
 return private.envelope(jsonb_build_object(
  'trip', to_jsonb(tr) - array['request_key','dispatched_by','closed_by'] || jsonb_build_object('rider_name', (select full_name from public.drivers d where d.user_id = tr.rider_user_id and d.station_id = tr.station_id)),
  'station', (select jsonb_build_object('name', s.name, 'phone', s.phone, 'latitude', s.latitude, 'longitude', s.longitude) from public.stations s where s.id = tr.station_id),
  'stops', coalesce((select jsonb_agg(jsonb_build_object('id', s.id, 'sequence', s.sequence, 'state', s.state, 'active', s.active, 'version', s.version, 'leg_km', s.leg_km,
    'station_km', s.station_km, 'manual_front_reason', s.manual_front_reason,
    'order', jsonb_build_object('id', o.id, 'order_no', o.order_no, 'status', o.status, 'customer_name', o.contact_name, 'contact_phone', o.contact_phone,
     'address_label', o.address_label, 'address_text', o.address_text, 'landmark', o.address_landmark, 'barangay', o.address_barangay,
     'latitude', o.address_latitude, 'longitude', o.address_longitude, 'total_units', o.total_units, 'expected_empties', o.expected_empties, 'note', o.note,
     'quoted_fee_centavos', o.quoted_fee_centavos, 'fee_centavos', coalesce(o.final_fee_centavos, o.quoted_fee_centavos),
     'amount_due_centavos', case when o.payment_method = 'gcash' then 0 else o.total_centavos end, 'payment_method', o.payment_method,
     'items', (select jsonb_agg(jsonb_build_object('name', i.product_name, 'quantity', i.quantity) order by i.product_name) from public.order_items i where i.order_id = o.id)),
    'attempt', (select jsonb_build_object('id', a.id, 'state', a.state, 'fee_decision', a.fee_decision, 'amount_due_centavos', a.amount_due_centavos, 'measured_km', a.measured_km,
     'failure_reason', a.failure_reason, 'empties_returned', a.empties_returned, 'arrived_at', a.arrived_at, 'resolved_at', a.resolved_at) from public.delivery_attempts a where a.stop_id = s.id),
    'payment', (select jsonb_build_object('tendered_centavos', p.tendered_centavos, 'change_centavos', p.change_centavos) from public.payments p join public.delivery_attempts a on a.id = p.attempt_id where a.stop_id = s.id)
   ) order by s.sequence) from public.trip_orders s join public.orders o on o.id = s.order_id where s.trip_id = tr.id), '[]'),
  'last_location', case when owner then (select jsonb_build_object('latitude', l.latitude, 'longitude', l.longitude, 'accuracy', l.accuracy, 'recorded_at', l.recorded_at)
   from public.rider_locations l where l.trip_id = tr.id order by l.recorded_at desc, l.id desc limit 1) end));
end $$;

-- Replaces 20261120000200: a GCash order is already paid, so its fee is never lowered at the door and nothing is due.
create or replace function public.mark_arrived(p_stop_id uuid, p_latitude numeric, p_longitude numeric, p_accuracy numeric, p_request_key uuid, p_fallback_reason text) returns jsonb language plpgsql security definer set search_path = '' as $$
declare s public.trip_orders; tr public.delivery_trips; o public.orders; r jsonb; payload jsonb; cur int; km numeric; mfee int; decision text; why text; aid uuid; due bigint;
begin
 select * into s from public.trip_orders where id = p_stop_id;
 if not found then raise exception 'Stop access denied.' using errcode = '42501'; end if;
 tr := private.assigned_trip(s.trip_id);
 payload := jsonb_build_object('stop_id', p_stop_id, 'latitude', p_latitude, 'longitude', p_longitude, 'accuracy', p_accuracy, 'fallback_reason', p_fallback_reason);
 r := private.replay(tr.station_id::text, 'mark_arrived', p_request_key, payload);
 if r is not null then return r; end if;
 select * into s from public.trip_orders where id = p_stop_id for update;
 select * into o from public.orders where id = s.order_id for update;
 if s.state <> 'pending' or not s.active then return private.envelope(jsonb_build_object('state', s.state), 'invalid_transition', jsonb_build_object('stop', 'This stop is already recorded.')); end if;
 cur := coalesce(o.final_fee_centavos, o.quoted_fee_centavos);
 if p_latitude is null or p_longitude is null then
  why := trim(coalesce(p_fallback_reason, ''));
  if length(why) not between 3 and 300 then return private.envelope('{}', 'validation', jsonb_build_object('fallback_reason', 'Location is unavailable. Say why, for example "GPS permission denied".')); end if;
  decision := 'fallback';
 elsif p_latitude not between -90 and 90 or p_longitude not between -180 and 180 or p_accuracy is null or p_accuracy < 0 then
  return private.envelope('{}', 'validation', jsonb_build_object('location', 'Invalid position.'));
 elsif p_accuracy > 100 then
  decision := 'fallback'; why := 'Location accuracy worse than 100 m';
 else
  km := private.haversine_km(o.station_latitude, o.station_longitude, p_latitude, p_longitude);
  mfee := private.fee_for(o.station_id, o.fee_version, km);
  decision := case when mfee is null or mfee = cur or (mfee < cur and o.payment_method = 'gcash') then 'unchanged' when mfee < cur then 'lowered' else 'flagged' end;
 end if;
 if decision = 'lowered' then
  update public.orders set final_fee_centavos = mfee, total_centavos = subtotal_centavos + mfee, version = version + 1, updated_at = now() where id = o.id;
  insert into public.station_audit_events(station_id, system_job, action, entity_id, request_key, before_values, after_values)
  values (o.station_id, 'arrival_fee_check', 'lower_delivery_fee', o.id, p_request_key, jsonb_build_object('fee_centavos', cur), jsonb_build_object('fee_centavos', mfee, 'measured_km', round(km, 3)));
  perform private.notify(o.station_id, o.customer_id, 'order:' || o.id || ':fee', 'order_fee_lowered', o.id, 'Your delivery fee was lowered',
   'The rider measured a shorter distance, so order ' || o.order_no || ' now costs ' || to_char((o.subtotal_centavos + mfee) / 100.0, 'FM999,990.00') || ' pesos.');
 elsif decision = 'flagged' then
  insert into public.order_reviews(station_id, order_id, kind, detail)
  values (o.station_id, o.id, 'fee_mismatch', format('Measured %s km (fee %s) is above the quoted fee %s. The customer pays the quote.', round(km, 1), mfee / 100, cur / 100)) on conflict do nothing;
 end if;
 due := case when o.payment_method = 'gcash' then 0 else o.subtotal_centavos + case when decision = 'lowered' then mfee else cur end end;
 insert into public.delivery_attempts(station_id, stop_id, order_id, arrival_latitude, arrival_longitude, arrival_accuracy, fallback_reason, measured_km, measured_fee_centavos,
  fee_decision, amount_due_centavos, actor_id)
 values (o.station_id, s.id, o.id, p_latitude, p_longitude, p_accuracy, why, km, mfee, decision, due, auth.uid())
 returning id into aid;
 update public.trip_orders set state = 'arrived', version = version + 1 where id = s.id;
 return private.remember(tr.station_id::text, 'mark_arrived', p_request_key, payload, private.envelope(jsonb_build_object('stop_id', s.id, 'attempt_id', aid, 'fee_decision', decision,
  'amount_due_centavos', due, 'measured_km', round(km, 2))));
end $$;

-- Replaces 20261120000200: a GCash order already has its verified payment; delivery only records the empties.
create or replace function public.record_delivery(p_payload jsonb, p_request_key uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare s public.trip_orders; tr public.delivery_trips; o public.orders; a public.delivery_attempts; r jsonb; tendered bigint; empties int; why text; v int;
begin
 if not private.uuid_text(p_payload->>'stop_id') then return private.envelope('{}', 'validation', jsonb_build_object('stop', 'Choose a stop.')); end if;
 select * into s from public.trip_orders where id = (p_payload->>'stop_id')::uuid;
 if not found then raise exception 'Stop access denied.' using errcode = '42501'; end if;
 tr := private.assigned_trip(s.trip_id);
 r := private.replay(tr.station_id::text, 'record_delivery', p_request_key, p_payload);
 if r is not null then return r; end if;
 select * into s from public.trip_orders where id = s.id for update;
 select * into o from public.orders where id = s.order_id for update;
 select * into a from public.delivery_attempts where stop_id = s.id for update;
 if s.version::text is distinct from p_payload->>'version' then return private.envelope(jsonb_build_object('version', s.version), 'stale_version'); end if;
 if s.state <> 'arrived' or a.state <> 'open' then return private.envelope('{}', 'invalid_transition', jsonb_build_object('stop', 'Tap "Arrived" before recording the result.')); end if;
 if p_payload->>'result' = 'delivered' then
  if coalesce(p_payload->>'tendered_centavos', '') !~ '^[0-9]{1,9}$' or coalesce(p_payload->>'empties_returned', '') !~ '^[0-9]{1,4}$' then
   return private.envelope('{}', 'validation', jsonb_build_object('tendered_centavos', 'Enter the cash received and the empty containers collected.'));
  end if;
  tendered := (p_payload->>'tendered_centavos')::bigint; empties := (p_payload->>'empties_returned')::int;
  if tendered < a.amount_due_centavos then
   return private.envelope('{}', 'validation', jsonb_build_object('tendered_centavos', 'The customer must pay the full amount of ' || to_char(a.amount_due_centavos / 100.0, 'FM999,990.00') || ' pesos.'));
  end if;
  update public.delivery_attempts set state = 'delivered', empties_returned = empties, resolved_at = now(), version = version + 1 where id = a.id;
  insert into public.payments as p(station_id, order_id, attempt_id, applied_centavos, tendered_centavos, change_centavos, expected_empties, empties_returned, collected_by, request_key)
  values (o.station_id, o.id, a.id, a.amount_due_centavos, tendered, tendered - a.amount_due_centavos, coalesce(o.expected_empties, 0), empties, auth.uid(), p_request_key)
  on conflict (order_id) do update set empties_returned = excluded.empties_returned, version = p.version + 1;
  update public.trip_orders set state = 'delivered', version = version + 1 where id = s.id;
  v := private.transition(o.id, 'delivered', null, p_request_key);
  if empties <> coalesce(o.expected_empties, 0) then
   insert into public.order_reviews(station_id, order_id, kind, detail) values (o.station_id, o.id, 'empties_mismatch', format('Expected %s empty containers, rider collected %s.', coalesce(o.expected_empties, 0), empties)) on conflict do nothing;
  end if;
  r := private.envelope(jsonb_build_object('stop_id', s.id, 'result', 'delivered', 'change_centavos', tendered - a.amount_due_centavos, 'order_version', v));
 elsif p_payload->>'result' = 'failed' then
  why := trim(coalesce(p_payload->>'failure_reason', ''));
  if length(why) not between 3 and 500 then return private.envelope('{}', 'validation', jsonb_build_object('failure_reason', 'Say why the delivery failed.')); end if;
  update public.delivery_attempts set state = 'failed', failure_reason = why, resolved_at = now(), version = version + 1 where id = a.id;
  update public.trip_orders set state = 'failed', active = false, version = version + 1 where id = s.id;
  update public.orders set redispatch_paused = true, driver_id = null where id = o.id;
  v := private.transition(o.id, 'ready', 'Delivery attempt failed: ' || why, p_request_key);
  insert into public.order_reviews(station_id, order_id, kind, detail) values (o.station_id, o.id, 'failed_attempt', why) on conflict do nothing;
  perform private.notify_station(o.station_id, 'order:' || o.id || ':' || v, 'delivery_failed', o.id, 'Delivery failed: ' || o.order_no, why);
  r := private.envelope(jsonb_build_object('stop_id', s.id, 'result', 'failed', 'order_version', v));
 else
  return private.envelope('{}', 'validation', jsonb_build_object('result', 'Choose delivered or failed.'));
 end if;
 return private.remember(tr.station_id::text, 'record_delivery', p_request_key, p_payload, r);
end $$;

-- Replaces 20261121000200: a GCash pickup is already paid; the counter records only the empties returned.
create or replace function public.record_pickup_collection(p_order_id uuid, p_payload jsonb, p_expected_version int, p_request_key uuid) returns jsonb language plpgsql security definer set search_path = '' as $$
declare o public.orders; r jsonb; payload jsonb := jsonb_build_object('order_id', p_order_id, 'payload', p_payload, 'expected_version', p_expected_version);
 tendered bigint; empties int; v int; pid uuid;
begin
 select * into o from public.orders where id = p_order_id;
 if not found or not private.station_admin(o.station_id) then raise exception 'Order access denied.' using errcode = '42501'; end if;
 r := private.replay(o.station_id::text, 'record_pickup_collection', p_request_key, payload);
 if r is not null then return r; end if;
 perform private.owner_guard(o.station_id);
 select * into o from public.orders where id = p_order_id for update;
 if o.version is distinct from p_expected_version then return private.envelope(jsonb_build_object('version', o.version), 'stale_version'); end if;
 if o.fulfillment <> 'pickup' or o.status <> 'ready' then return private.envelope('{}', 'invalid_transition', jsonb_build_object('order', 'Only a ready pickup order can be collected.')); end if;
 if o.payment_method = 'gcash' then
  if coalesce(p_payload->>'empties_returned', '') !~ '^[0-9]{1,4}$' then
   return private.envelope('{}', 'validation', jsonb_build_object('empties_returned', 'Enter the empty containers returned.'));
  end if;
  empties := (p_payload->>'empties_returned')::int; tendered := o.total_centavos;
  update public.payments set empties_returned = empties, version = version + 1 where order_id = o.id and state = 'verified' returning id into pid;
  if pid is null then return private.envelope('{}', 'payment_unverified', jsonb_build_object('order', 'Verify the GCash payment first.')); end if;
 else
  if coalesce(p_payload->>'tendered_centavos', '') !~ '^[0-9]{1,9}$' or coalesce(p_payload->>'empties_returned', '') !~ '^[0-9]{1,4}$' then
   return private.envelope('{}', 'validation', jsonb_build_object('tendered_centavos', 'Enter the cash received and the empty containers returned.'));
  end if;
  tendered := (p_payload->>'tendered_centavos')::bigint; empties := (p_payload->>'empties_returned')::int;
  if tendered < o.total_centavos then return private.envelope('{}', 'validation', jsonb_build_object('tendered_centavos', 'The customer must pay the full amount of ' || to_char(o.total_centavos / 100.0, 'FM999,990.00') || ' pesos.')); end if;
  -- The owner takes the cash at the counter, so there is no rider handover: the payment is verified on the spot.
  insert into public.payments(station_id, order_id, applied_centavos, tendered_centavos, change_centavos, expected_empties, empties_returned, collected_by, request_key,
   state, verified_by, verified_at, verify_note)
  values (o.station_id, o.id, o.total_centavos, tendered, tendered - o.total_centavos, coalesce(o.expected_empties, 0), empties, auth.uid(), p_request_key,
   'verified', auth.uid(), now(), 'Received at the station counter') returning id into pid;
  insert into public.station_audit_events(station_id, actor_id, action, entity_id, request_key, after_values)
  values (o.station_id, auth.uid(), 'verify_payment', pid, p_request_key, jsonb_build_object('applied_centavos', o.total_centavos, 'empties_returned', empties, 'source', 'pickup_counter'));
 end if;
 v := private.transition(o.id, 'collected', null, p_request_key);
 if empties <> coalesce(o.expected_empties, 0) then
  insert into public.order_reviews(station_id, order_id, kind, detail) values (o.station_id, o.id, 'empties_mismatch', format('Expected %s empty containers, received %s.', coalesce(o.expected_empties, 0), empties)) on conflict do nothing;
 end if;
 return private.remember(o.station_id::text, 'record_pickup_collection', p_request_key, payload, private.envelope(jsonb_build_object('order_id', o.id, 'payment_id', pid, 'status', 'collected', 'version', v, 'change_centavos', tendered - o.total_centavos, 'payment_state', 'verified')));
end $$;

revoke all on function private.image_data(text) from public, anon, authenticated, service_role;
revoke all on function public.save_station_gcash(uuid, text, uuid), public.verify_gcash_payment(uuid, int, uuid) from public, anon, authenticated, service_role;
grant execute on function public.save_station_gcash(uuid, text, uuid), public.verify_gcash_payment(uuid, int, uuid) to authenticated;
commit;
