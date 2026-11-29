// The staff read tools - one per api/v1 read, each behind the scope that
// area needs. A tool whose scope this connection lacks is never registered,
// so the model only ever chooses between tools that can work.
//
// Each entry is data: what the model sees (title, description, input,
// output) and how it maps onto api/v1 (path, query). registerReadTools()
// turns them into MCP tools. PHP decides which records come back; nothing
// here filters.

import { z } from "zod";

import { portalCall } from "./call.js";
import * as S from "./schemas.js";

export const READ_ONLY = {
  readOnlyHint: true,
  destructiveHint: false,
  idempotentHint: true,
  openWorldHint: false,
};

// ── Inputs ──────────────────────────────────────────────────────────────

const recordId = (what) => z.number().int().positive().describe(what);
const clientId = recordId("The client's id - from search_clients");
const date = (what) =>
  z
    .string()
    .regex(/^\d{4}-\d{2}-\d{2}$/, "must be a date like 2026-10-05")
    .describe(what);
const paging = {
  cursor: z.string().max(500).optional().describe("next_cursor from the previous page"),
  limit: z.number().int().min(1).max(100).optional().describe("Items per page (default 25)"),
};

const ORDER = "Newest first.";

// The nine content types admin-content-form.html offers (CONTENT_TYPE_TITLES
// in api/v1/_helpers.php), as list_content_types returns their ids.
export const CONTENT_TYPE_IDS = [
  "articles", "campaign", "design", "events", "photos",
  "reports", "social_media", "training", "videos",
];

export const READ_TOOLS = [
  // ── Clients ───────────────────────────────────────────────────────────
  {
    name: "search_clients",
    scope: "clients:read",
    title: "Find clients",
    description:
      "Lists the clients you can see - every client for the Director, otherwise the ones " +
      "assigned to you - optionally matching a name, email or company. " + ORDER +
      " Use it to find a client's id for the other tools.",
    input: { query: z.string().max(100).optional().describe("Part of a name, email or company"), ...paging },
    output: S.page(S.clientListItem),
    path: "clients.php",
  },
  {
    name: "get_client_overview",
    scope: "clients:read",
    title: "Client overview",
    description:
      "Everything about one client in a single call: profile, team, open forms, recent " +
      "responses, upcoming and recent content, upcoming meetings and active projects. " +
      "Start here for 'tell me about client X'. Sections your connection can't see are " +
      "listed in not_included.",
    input: { client: clientId },
    output: S.clientOverview,
    path: "clients.php",
    query: ({ client }) => ({ id: client }),
  },
  {
    name: "get_client_team",
    scope: "clients:read",
    title: "Client's team",
    description: "The staff assigned to a client - account managers, super admins and SEO admins.",
    input: { client: clientId },
    output: S.clientTeam,
    path: "clients.php",
    query: ({ client }) => ({ id: client, part: "team" }),
  },
  {
    name: "get_my_client_note",
    scope: "clients:read",
    title: "My note about a client",
    description:
      "Your own private note about a client. Notes belong to whoever wrote them, so " +
      "nobody else's is ever shown. Only those who may edit clients keep notes (the Director and account managers, by default).",
    input: { client: clientId },
    output: S.clientNote,
    path: "clients.php",
    query: ({ client }) => ({ id: client, part: "note" }),
  },

  // ── Forms ─────────────────────────────────────────────────────────────
  {
    name: "list_forms",
    scope: "forms:read",
    title: "List forms",
    description:
      "Forms built for clients. The Director and account managers see every form; " +
      "everyone else the forms they wrote. Forms admins send each other are team forms: list_team_forms. " + ORDER,
    input: {
      client: clientId.optional(),
      status: z.enum(["pending_review", "pending", "rejected", "completed"]).optional(),
      ...paging,
    },
    output: S.page(S.formItem),
    path: "forms.php",
  },
  {
    name: "get_form",
    scope: "forms:read",
    title: "Get a form",
    description: "One client form with its questions, review state and how many responses it has. A team form is get_team_form.",
    input: { id: recordId("The form's id") },
    output: S.formDetail,
    path: "forms.php",
  },
  {
    name: "list_forms_awaiting_review",
    scope: "forms:read",
    title: "Forms awaiting review",
    description:
      "The review queue: forms waiting for approval before their client can see them. " +
      "Reviewers (the Director, account managers) see the whole queue; anyone else their " +
      "own forms still waiting. Approving and returning happen in the portal.",
    input: { ...paging },
    output: S.reviewQueue,
    path: "forms.php",
    query: (args) => ({ ...args, queue: 1 }),
  },
  {
    name: "list_form_responses",
    scope: "forms:read",
    title: "List form responses",
    description:
      "Submitted answers to forms, from the clients you can see. Filter by form or client. " +
      ORDER + " Open one with get_form_response.",
    input: { form: recordId("A form's id").optional(), client: clientId.optional(), ...paging },
    output: S.page(S.responseItem),
    path: "responses.php",
  },
  {
    name: "get_form_response",
    scope: "forms:read",
    title: "Get a form response",
    description:
      "One client's answers, question by question. Uploaded files are named but not " +
      "included - they stay in the portal.",
    input: { id: recordId("The response's id") },
    output: S.responseDetail,
    path: "responses.php",
  },

  // ── Inquiries ─────────────────────────────────────────────────────────
  {
    name: "list_inquiries",
    scope: "inquiries:read",
    title: "List consultation inquiries",
    description: "The public consultation forms, with how many leads each has had. " + ORDER,
    input: { status: z.enum(["active", "inactive"]).optional(), ...paging },
    output: S.page(S.inquiryItem),
    path: "inquiries.php",
  },
  {
    name: "get_inquiry_form",
    scope: "inquiries:read",
    title: "Get a consultation inquiry",
    description: "One consultation inquiry with its intro text and questions.",
    input: { id: recordId("The inquiry's id") },
    output: S.inquiryDetail,
    path: "inquiries.php",
  },
  {
    name: "list_inquiry_leads",
    scope: "inquiries:read",
    title: "List leads",
    description:
      "People who answered a consultation inquiry, with their answers. Without `inquiry`, " +
      "leads from every inquiry. " + ORDER,
    input: {
      inquiry: recordId("An inquiry's id").optional(),
      since: date("Only leads submitted on or after this day").optional(),
      cursor: paging.cursor,
      limit: z.number().int().min(1).max(50).optional().describe("Items per page (default 20)"),
    },
    output: S.page(S.lead),
    path: "leads.php",
  },
  {
    name: "get_inquiry_lead",
    scope: "inquiries:read",
    title: "Get a lead",
    description: "One lead's answers, labelled with the inquiry's questions.",
    input: { id: recordId("The lead's id") },
    output: S.lead.shape,
    path: "leads.php",
  },

  // ── Content ───────────────────────────────────────────────────────────
  {
    name: "list_content",
    scope: "content:read",
    title: "List content",
    description:
      "Posts written for clients. The Director and account managers see them all; everyone " +
      "else their own. Newest first - or, with from/to, forward in time like a calendar. " +
      "A scheduled post goes live on its own when its time comes.",
    input: {
      client: clientId.optional(),
      from: date("Going live on or after this day").optional(),
      to: date("Going live on or before this day").optional(),
      status: z.enum(["draft", "scheduled", "published"]).optional(),
      ...paging,
    },
    output: S.page(S.contentItem),
    path: "content.php",
  },
  {
    name: "get_content",
    scope: "content:read",
    title: "Get a post",
    description:
      "One post with its full caption, its priority, the team on it and their notes, and the client's approval " +
      "if anyone asked for it (every round, with the team's note and the client's comment).",
    input: { id: recordId("The post's id") },
    output: S.contentDetail,
    path: "content.php",
  },
  {
    name: "list_content_types",
    scope: "content:read",
    title: "Content types",
    description: "The kinds of post the portal offers (Articles, Videos, Social Media...).",
    input: {},
    output: S.contentTypes,
    path: "content.php",
    query: () => ({ types: 1 }),
  },
  {
    name: "list_content_teammates",
    scope: "content:write",
    title: "Who can work on a post",
    description:
      "The people who can be put on a post: its client's team (account managers, Super Admins and " +
      "Admins assigned to the client). Give the post's id, or a client for a new post. Use their " +
      "ids for team in create_content_draft or update_content_draft.",
    input: {
      id: recordId("A post's id - from list_content").optional(),
      client: clientId.optional(),
    },
    output: S.contentTeammates,
    path: "content.php",
    query: (args) => ({ ...args, teammates: 1 }),
  },

  // ── Appointments ──────────────────────────────────────────────────────
  {
    name: "list_meetings",
    scope: "calendar:read",
    title: "Appointments",
    description:
      "Your meetings between two days - with the clients assigned to you and the ones you host, guests included: " +
      "what the portal's Appointments page shows. Defaults to the next 30 days; at most 366 at a time. " +
      "Posts going live are in list_content, project phases in get_project. " +
      "To book or send a meeting, use add_meeting (confirmed), send_booking_request (a link to pick a time) " +
      "or propose_meeting.",
    input: {
      from: date("First day (default today)").optional(),
      to: date("Last day (default 30 days after from)").optional(),
      client: clientId.optional(),
    },
    output: S.meetingList,
    path: "calendar.php",
  },
  {
    name: "list_pending_approvals",
    scope: "calendar:read",
    title: "Meetings waiting for an answer",
    description:
      "Meeting requests still open: those clients sent that staff need to answer, and " +
      "those staff sent that clients haven't answered yet.",
    input: {},
    output: S.pendingApprovals,
    path: "calendar.php",
    query: () => ({ pending: 1 }),
  },
  {
    name: "get_meeting",
    scope: "calendar:read",
    title: "Get a meeting",
    description: "One meeting or meeting request, with its client or guest, topic, notes and length.",
    input: { id: recordId("The meeting's id") },
    output: S.meeting.shape,
    path: "calendar.php",
  },
  {
    name: "list_booking_requests",
    scope: "calendar:read",
    title: "Booking links sent",
    description:
      "Your booking requests - links sent to a client or a guest to pick one of your open times - " +
      "with their state (open, picked, booked, declined, expired, cancelled) and how many people opened them. " +
      "Every one for the Director. A picked time waits in list_pending_approvals (waiting_on_you).",
    input: {},
    output: S.bookingRequests,
    path: "calendar.php",
    query: () => ({ booking_requests: 1 }),
  },
  {
    name: "get_open_times",
    scope: "calendar:read",
    title: "My open times",
    description:
      "When you're free to meet: your open times over the next days, worked out like a booking link " +
      "(your hours, minus days off and meetings, the gap between them and the minimum notice), " +
      "plus the availability they come from. Set on the portal's Appointments page.",
    input: { days: z.number().int().min(1).max(90).optional().describe("How many days ahead (default 14)") },
    output: S.openTimes,
    path: "calendar.php",
    query: (args) => ({ ...args, open_times: 1 }),
  },

  // ── Projects ──────────────────────────────────────────────────────────
  {
    name: "list_projects",
    scope: "projects:read",
    title: "List projects",
    description:
      "Client projects you can see: your clients', the ones you manage and the ones " +
      "you're a member of. " + ORDER,
    input: {
      client: clientId.optional(),
      status: z.enum(["planning", "active", "review", "completed"]).optional(),
      ...paging,
    },
    output: S.page(S.projectItem),
    path: "projects.php",
  },
  {
    name: "get_project",
    scope: "projects:read",
    title: "Get a project",
    description:
      "One project with its members and its phases (the task updates). is_live says whether the " +
      "client can see a phase yet. Each phase carries its date (every phase has one and is on the calendars), priority, the team's notes, " +
      "its teammates and its Assigned table (which teammates work on it, what they do, todo / " +
      "in_progress / done - each person sets their own). is_complete is worked out: everyone assigned " +
      "is done. It also lists the gallery, attached files (for the team only) and can_delete.",
    input: { id: recordId("The project's id") },
    output: S.projectDetail,
    path: "projects.php",
  },
  {
    name: "list_phase_teammates",
    scope: "projects:write",
    title: "Who can work on a phase",
    description:
      "The people who can be put on a project's phases: the staff assigned to its client, its manager " +
        "and its members - everyone who can open the project. Use their ids for " +
      "team and assignments in post_project_update or update_task.",
    input: { id: recordId("The project's id - from list_projects") },
    output: S.phaseTeammates,
    path: "projects.php",
    query: (args) => ({ ...args, teammates: 1 }),
  },
  {
    name: "list_my_phases",
    scope: "projects:read",
    title: "My phases",
    description:
      "Only the phases you are assigned to, with your status on each (todo, in_progress, done) and " +
      "what you noted. For everything on the admin dashboard - teammate phases and content posts " +
      "too - use get_dashboard. Change your own status with set_my_phase_status.",
    input: {},
    output: S.myPhases,
    path: "projects.php",
    query: () => ({ mine: 1 }),
  },
  {
    name: "get_dashboard",
    scope: "projects:read",
    title: "Dashboard",
    description:
      "What the portal's Dashboard page shows you. Your own tasks: phases you are assigned to, phases you " +
      "are a teammate on, and content posts you are on (when this connection can read content), each " +
      "with your own status (todo, in_progress, done) and due date, soonest first, plus the counts and how " +
      "many projects you can see. Change a phase with set_my_phase_status and a post with set_my_post_status. " +
      "For the Director it also returns team: the Team overview - one row for every phase and post (with or " +
      "without people on it), with everyone " +
      "on it and their own status, the item's status (todo = New until someone starts, in_progress once " +
      "anyone has, done when everyone is done or the phase is complete or the post is published; a scheduled " +
      "post is at least in_progress), how many " +
      "are done, whether it is overdue, the counts, and what needs attention (phases nobody is assigned to, " +
      "forms to review, meeting requests waiting). Start here for \"what's on my dashboard?\", \"how is the " +
      "team doing?\" or \"what's late?\". Other people's statuses are read-only: each person sets their own.",
    input: {},
    output: S.myTasks,
    path: "projects.php",
    query: () => ({ tasks: 1 }),
  },

  // ── Notifications ─────────────────────────────────────────────────────
  {
    name: "list_my_notifications",
    scope: "notifications:read",
    title: "My notifications",
    description:
      "Your own portal notifications. An announcement opens in full with get_announcement " +
      "(announcement_id); a team form with get_team_form (team_form_id). " + ORDER,
    input: { unread: z.boolean().optional().describe("Only unread ones"), ...paging },
    output: S.notifications,
    path: "notifications.php",
    query: ({ unread, ...rest }) => ({ ...rest, unread: unread ? 1 : undefined }),
  },
  {
    name: "get_announcement",
    scope: "notifications:read",
    title: "One announcement",
    description:
      "An announcement in full - title, description and date. Its notification only carries a preview; " +
      "the id is the notification's announcement_id. Only ones you were sent or wrote.",
    input: { id: recordId("The announcement_id from list_my_notifications") },
    output: S.announcement,
    path: "announcements.php",
  },

  // ── Team forms (forms admins send each other) ────────────────────────────
  {
    name: "list_team_forms",
    scope: "team_forms:read",
    title: "Team forms",
    description:
      "Forms other admins sent you (waiting ones first) and the ones you sent, with how many have answered. " +
      "Up to 200 of each, newest first.",
    input: {},
    output: S.teamFormList,
    path: "team-forms.php",
  },
  {
    name: "get_team_form",
    scope: "team_forms:read",
    title: "One team form",
    description:
      "A team form's questions and your own answers - and, if you sent it (or may see every team form), " +
      "who has answered and what they said.",
    input: { id: recordId("The team form's id - from list_team_forms or a notification") },
    output: S.teamForm,
    path: "team-forms.php",
  },

  // ── Activity reports (planned, filled in, sent and reviewed activity by activity) ──
  {
    name: "list_my_activity_reports",
    scope: "activity_reports:read",
    title: "My activity reports",
    description:
      "Your own activity reports: every one you haven't sent yet, from any day (open_reports), then your last 30, " +
      "newest first, each with how many activities are done, its activities by status (activity_counts), where it " +
      "stands and who reviews it. You may have several on one day; today_report is the first one made today. Open " +
      "one with get_activity_report; fill it in with update_report_activity (and add_report_activity on a report " +
      "someone else planned), write the end of the day with save_end_of_day, and send it with close_activity_report " +
      "whenever it's ready. With can_plan_own, create another with plan_my_activity_report at any time.",
    input: {},
    output: S.myDailyReports,
    path: "activity-reports.php",
  },
  {
    name: "get_activity_report",
    scope: "activity_reports:read",
    title: "One activity report",
    description:
      "An activity report's activities - status, outcome, count, each one's review, and whether its author added it " +
      "(added_by_author) - plus its reviewers, the author's end-of-day note (outstanding work, tomorrow's priorities, " +
      "challenges with challenge_priority; high means they need help), its files and what you may do with it " +
      "(can_edit until it's sent, can_fix_sent_back, can_add_own_activities, can_review_activities, can_review_report). Only reports " +
      "you may see: your own, the ones you planned or review, your team's if you review it.",
    input: { id: recordId("The report's id - from list_my_activity_reports, list_team_activity_reports or a notification") },
    output: S.dailyReport,
    path: "activity-reports.php",
  },
  {
    name: "list_team_activity_reports",
    scope: "activity_reports:read",
    title: "Team activity reports",
    description:
      "The activity reports you review, plan or may see, for a day or a range (today by default), the ones needing " +
      "someone first. status awaiting lists those with Done work to review; waiting_for_me counts the ones sent " +
      "to you; activity_counts adds up the activities of every matching report by status. For reviewers, planners " +
      "and whoever sees every report.",
    input: {
      from: date("First day, YYYY-MM-DD (default today)").optional(),
      to: date("Last day (default: from)").optional(),
      status: z.enum(["awaiting", "changes", "reviewed", "sent", "in_progress", "planned"]).optional(),
      department: recordId("A department's id").optional(),
      ...paging,
    },
    output: S.teamDailyReports,
    path: "activity-reports.php",
    query: (args) => ({ ...args, team: 1 }),
  },
  {
    name: "list_activity_report_reviewers",
    scope: "activity_reports:read",
    title: "Who can review my activity report",
    description:
      "The people you can pick to review your own activity report: the Director and whoever reviews team reports, " +
      "never you. default_ids is the portal's starting pick (your Account Manager, else the Director). Use it before " +
      "plan_my_activity_report; can_plan_own says whether you may create your own reports at all.",
    input: {},
    output: S.activityReportReviewers,
    path: "activity-reports.php",
    query: () => ({ reviewers: 1 }),
  },

  // ── Messages (the portal's Messages page: direct chats with other admins) ──
  {
    name: "list_messages",
    scope: "messages:read",
    title: "Messages: my chats",
    description:
      "The portal's Messages page: your chats with other admins, the latest first, each with the last " +
      "message and how many you haven't read. Open one with read_chat, write with send_message. " +
      "Private to the two people in each - nobody else, the Director included, can read yours, and Tracking " +
      "doesn't record them.",
    input: { ...paging },
    output: S.conversations,
    path: "messages.php",
  },
  {
    name: "read_chat",
    scope: "messages:read",
    title: "Messages: read a chat",
    description:
      "Every message between you and one other admin, newest first, page by page - what the chat shows on " +
      "the Messages page. Reading does not clear the unread count - use mark_chat_read for that. Reply " +
      "with send_message.",
    input: { with: recordId("The other admin's id - from list_messages or list_message_people"), ...paging },
    output: S.conversation,
    path: "messages.php",
  },
  {
    name: "list_message_people",
    scope: "messages:read",
    title: "Messages: who I can message",
    description: "The active admins you can start a chat with on the Messages page, by name.",
    input: {},
    output: S.messagePeople,
    path: "messages.php",
    query: () => ({ people: 1 }),
  },

  // ── Client messages (the Clients tab of Messages) ──
  {
    name: "list_client_chats",
    scope: "messages:read",
    title: "Messages: my client chats",
    description:
      "The Clients tab of the portal's Messages page: one chat per client you answer, the latest first, each with its " +
      "last message and how many you haven't read. You answer a client when you are on their team and hold 'Write " +
      "to clients in Messages' (Account Managers by default); empty otherwise. The Director has every client, " +
      "for a chat of their own (chat 'director') that the account managers never see, and never sees theirs; the " +
      "client can reply there once the Director has written first. Open one with read_client_chat, write with " +
      "send_client_message.",
    input: { ...paging },
    output: S.clientChats,
    path: "client-messages.php",
  },
  {
    name: "read_client_chat",
    scope: "messages:read",
    title: "Messages: read a client chat",
    description:
      "Every message in one client's chat, newest first, page by page. Reading does not clear the unread count - " +
      "use mark_client_chat_read for that. Reply with send_client_message. side 'system' rows are notes from the " +
      "portal (an account manager joining or leaving); deleted messages keep their place with a null body; edited " +
      "ones say so. For the Director it is the Director's own chat with the client (chat 'director').",
    input: { client: recordId("The client's id - from list_client_chats"), ...paging },
    output: S.clientChat,
    path: "client-messages.php",
  },

  // ── Tracking (the Director's) ───────────────────────────────────────────
  {
    name: "get_tracking",
    scope: "events:read",
    title: "Tracking",
    description:
      "The Changes tab of the portal's Tracking page: what every admin changed in the portal - in the browser or through an " +
      "AI assistant - with who, when (ISO-8601 UTC: show it in the person's own time) and a one-line " +
      "summary: projects, phases, content, forms, team forms, inquiries, meetings, clients, the team and settings. " +
      "Messages between admins are never recorded. " +
      ORDER + " Kept for 12 months. Filter by admin (an id from get_settings), area, client (from " +
      "search_clients), dates (UTC days) or text. Use it for \"what did Sara do this week?\" or " +
      "\"who deleted that project?\". Calls AI assistants made are in get_ai_activity.",
    input: {
      actor_id: recordId("Only this admin's changes - an id from get_settings").optional(),
      area: z
        .enum(["client", "project", "phase", "content", "form", "inquiry", "meeting", "source", "announcement", "team_form", "admin", "settings"])
        .optional()
        .describe("Only one area; admin means changes to the team"),
      client_id: recordId("Only changes about this client - from search_clients").optional(),
      from: date("On or after this day").optional(),
      to: date("On or before this day").optional(),
      q: z.string().max(100).optional().describe("Text in the summary, the item's name or the admin's name"),
      ...paging,
    },
    output: S.adminEvents,
    path: "events.php",
  },
  {
    name: "get_ai_activity",
    scope: "events:read",
    title: "Tracking: AI activity",
    description:
      "The AI activity tab of the portal's Tracking page: every call an AI assistant made into the portal, " +
      "by staff and clients, reads and refusals included - who, through which app, which tool, whether it " +
      "worked and when (ISO-8601 UTC: show it in the person's own time). Never what was sent or returned. " +
      ORDER + " Filter by person (kind and id), app (an app_id from an earlier result), result or dates (UTC " +
      "days). Use it for \"which assistants are people using?\" or \"what did Sara's assistant get refused?\". " +
      "What people changed is in get_tracking.",
    input: {
      person_kind: z.enum(["staff", "client"]).optional().describe("Only staff's or only clients' calls"),
      person_id: recordId("Only this person's calls - their id, with person_kind").optional(),
      app: z.string().max(64).optional().describe("Only this app's calls - an app_id from an earlier result"),
      result: z.enum(["ok", "refused"]).optional().describe("Only calls that worked, or only refused ones"),
      from: date("On or after this day").optional(),
      to: date("On or before this day").optional(),
      ...paging,
    },
    output: S.aiActivity,
    path: "ai-activity.php",
  },

  // ── Settings (the Director's) ────────────────────────────────────────────
  {
    name: "get_settings",
    scope: "settings:read",
    title: "Portal settings",
    description:
      "Everything on the Settings page: the website address, logo, login page slides " +
      "(with their ids, in display order) and the admin team - each admin's id, role, " +
      "whether they can sign in, and who manages them. Start here before changing a setting " +
      "or an admin; the ids the change tools take come from this.",
    input: {},
    output: S.settings,
    path: "settings.php",
  },
  {
    name: "get_permissions",
    scope: "settings:read",
    title: "Permissions",
    description:
      "Settings > Permissions: every permission key, what each role (Admin, Super Admin, Account Manager) gets, " +
      "and each admin's exceptions to their role and what they end up holding. The Director holds them all. " +
      "Start here before set_role_permissions or set_admin_permissions; the keys and admin ids come from this.",
    input: {},
    output: S.permissions,
    path: "permissions.php",
  },

  // ── A client's own account (self:read) ────────────────────────────────
  // Only ever the caller's own records - api/v1/me takes the client from
  // the token, never from an argument.
  {
    name: "my_overview",
    scope: "self:read",
    title: "My overview",
    description:
      "What's waiting on you and what's coming up: meeting requests to answer, upcoming " +
      "meetings, forms to fill in, recent posts, your projects and unread notifications. " +
      "Start here.",
    input: {},
    output: S.myOverview,
    path: "me/overview.php",
  },
  {
    name: "my_calendar",
    scope: "self:read",
    title: "My calendar",
    description:
      "Your meetings between two days, the posts that went live in them, and the updates on your " +
      "projects dated in them - what your Dashboard calendar shows. Defaults to the next 30 days.",
    input: {
      from: date("First day (default today)").optional(),
      to: date("Last day (default 30 days after from)").optional(),
    },
    output: S.myCalendar,
    path: "me/calendar.php",
  },
  {
    name: "list_my_booking_requests",
    scope: "self:read",
    title: "Meeting times to pick",
    description:
      "Your team asked you to pick a meeting time: each request with the times you can choose from. " +
      "Pick one with pick_meeting_time.",
    input: {},
    output: S.myBookingRequests,
    path: "me/calendar.php",
    query: () => ({ booking_requests: 1 }),
  },
  {
    name: "get_my_meeting",
    scope: "self:read",
    title: "One of my meetings",
    description: "One meeting or meeting request, with its topic and notes.",
    input: { id: recordId("The meeting's id") },
    output: S.myMeeting.shape,
    path: "me/calendar.php",
  },
  {
    name: "my_forms",
    scope: "self:read",
    title: "My forms",
    description: "Forms your team has sent you: to fill in (pending) or sent (completed). " + ORDER,
    input: { status: z.enum(["pending", "completed"]).optional(), ...paging },
    output: S.page(S.myFormItem),
    path: "me/forms.php",
  },
  {
    name: "get_my_form",
    scope: "self:read",
    title: "One of my forms",
    description: "A form's questions - and your answers, if you've sent it.",
    input: { id: recordId("The form's id") },
    output: S.myForm,
    path: "me/forms.php",
  },
  {
    name: "my_content",
    scope: "self:read",
    title: "My content",
    description: "Posts your team has published for you. Newest first - or, with from/to, forward in time.",
    input: {
      from: date("Live on or after this day").optional(),
      to: date("Live on or before this day").optional(),
      ...paging,
    },
    output: S.myPosts,
    path: "me/content.php",
  },
  {
    name: "my_pending_approvals",
    scope: "self:read",
    title: "Posts waiting for my approval",
    description:
      "Posts your team asked you to approve before they go out - the Content page shows them too. By default only " +
      "the ones still waiting for you; all: true adds the ones already answered. Each has every round: the team's " +
      "note and your comment. Answer with answer_content_approval.",
    input: { all: z.boolean().optional().describe("Include posts already answered"), ...paging },
    output: S.myApprovals,
    path: "me/approvals.php",
    query: ({ all, ...rest }) => ({ ...rest, all: all ? 1 : undefined }),
  },
  {
    name: "my_projects",
    scope: "self:read",
    title: "My projects",
    description: "Your projects and how far along each is.",
    input: {},
    output: S.myProjects,
    path: "me/projects.php",
  },
  {
    name: "get_my_project",
    scope: "self:read",
    title: "One of my projects",
    description: "A project with the updates your team has published on it.",
    input: { id: recordId("The project's id") },
    output: S.myProject,
    path: "me/projects.php",
  },
  {
    name: "my_team",
    scope: "self:read",
    title: "My team",
    description:
      "The people on your account, who each have their own login, and its pending invites if you " +
      "own the account. can_manage says whether you do.",
    input: {},
    output: S.myTeam,
    path: "me/team.php",
  },
  {
    name: "my_messages",
    scope: "self:read",
    title: "My messages",
    description:
      "One of your chats on the portal's Messages page, newest first, page by page. chat 'team' (the default) is " +
      "your account managers; 'director' is the Director's, which you only have once the Director has written to " +
      "you (chats lists the ones you have). Everyone on your account shares both. With no account manager assigned, " +
      "the team chat can be read but not written in (can_send false). side 'system' rows are notes from the portal " +
      "(an account manager joining or leaving); deleted messages keep their place with a null body. Reading does " +
      "not clear the unread count - use mark_my_messages_read. Write with send_my_message.",
    input: {
      chat: z.enum(["team", "director"]).optional().describe("team (the default) or director"),
      ...paging,
    },
    output: S.myMessages,
    path: "me/messages.php",
  },
  {
    name: "my_notifications",
    scope: "self:read",
    title: "My notifications",
    description: "Your portal notifications. " + ORDER,
    input: { unread: z.boolean().optional().describe("Only unread ones"), ...paging },
    output: S.notifications,
    path: "me/notifications.php",
    query: ({ unread, ...rest }) => ({ ...rest, unread: unread ? 1 : undefined }),
  },
  {
    name: "get_my_announcement",
    scope: "self:read",
    title: "One announcement",
    description:
      "An announcement your account team sent you, in full - the notification only carries a preview. The id is the " +
      "notification's announcement_id.",
    input: { id: recordId("The announcement_id from my_notifications") },
    output: S.announcement,
    path: "me/announcements.php",
  },
];

/** Registers every read tool `scopes` allows. Returns their names. */
export function registerReadTools(server, { auth, requestId, scopes }) {
  const registered = [];
  for (const tool of READ_TOOLS) {
    if (!scopes.includes(tool.scope)) continue;
    server.registerTool(
      tool.name,
      {
        title: tool.title,
        description: tool.description,
        inputSchema: tool.input,
        outputSchema: tool.output,
        annotations: READ_ONLY,
      },
      async (args) =>
        portalCall({
          auth,
          requestId,
          tool: tool.name,
          path: tool.path,
          query: tool.query ? tool.query(args) : args,
          schema: z.object(tool.output),
        })
    );
    registered.push(tool.name);
  }
  return registered;
}
