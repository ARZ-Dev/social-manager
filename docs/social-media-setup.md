# Social Media (Facebook, Instagram, Boosts) — setup

> Google Ads, BSB (SMS & WhatsApp) and the Messages tab's response times are described in
> [google-ads-and-bsb-setup.md](google-ads-and-bsb-setup.md).

Each company connects through **its own Meta app**. The App ID and App Secret are
entered per company in **Companies → Edit → Meta app**. The same instructions are
shown in the form under "How do I get the App ID and App Secret?".

## 1. Create the company's Meta app

1. Go to <https://developers.facebook.com/apps> and log in with the Facebook account
   that manages the company's Page (register as a developer if asked, it's free).
2. **Create app** → use case **Other** → app type **Business**. Name it and pick the
   company's Business portfolio if it has one.
3. Add products: **Facebook Login for Business**, **Instagram** (API setup with
   Facebook login), **Messenger**, **Marketing API**.
4. **Facebook Login for Business → Settings → Valid OAuth Redirect URIs:** add
   `{APP_URL}/social/callback` (the company form shows the exact URL with a Copy
   button). Meta requires HTTPS except for `localhost`.
5. **App settings → Basic:** copy the **App ID** and the **App Secret** (click *Show*)
   and paste them into the company form. Also fill in Privacy Policy URL, icon and
   category. Meta needs these before going live.
6. **Development mode:** only people listed under **App roles → Roles** can connect.
   Add whoever will click *Connect*.
7. **Going live:** request these permissions in **App Review**, complete **Business
   verification**, then switch the app to **Live**:
   `business_management, pages_show_list, pages_read_engagement, pages_read_user_content, read_insights, pages_messaging, instagram_basic, instagram_manage_insights, instagram_manage_comments, instagram_manage_messages, ads_read`

The secret is stored encrypted and never shown again. Leave the field blank when
editing to keep it, and clear the App ID to remove both.

**Extra access some features need** (request in App Review, as above):

- **Hashtags** (Listening tab): the **Instagram Public Content Access** feature.
- **@mentions** in captions and comments: the Instagram `mentions` webhook (see section 6)
  and advanced access to `instagram_manage_comments`.
- **Lead form entries**: `leads_retrieval`, `pages_manage_ads` and `ads_management`. These are
  only asked for when `META_LEADS=true` (section 2), because two of them can change ads.
  Turn it on once Meta has approved them, then click **Connect** again.

## 2. Optional `.env` settings (apply to all companies)

```
META_GRAPH_VERSION=v23.0
META_HISTORY_DAYS=90
META_LEADS=false          # read lead form entries (needs the lead permissions above)
META_STORIES_MINUTES=60   # how often social:stories reads live stories
```

## 3. Permissions in the app

Assign these from **Roles** to any role:

| Permission          | Allows                                   |
|---------------------|------------------------------------------|
| `social-list`       | See the Social Media tab and its data     |
| `social-connect`    | Link Facebook Pages / Instagram / ad accounts |
| `social-disconnect` | Unlink an account (deletes its fetched data) |
| `social-sync`       | Use the **Fetch data** button             |

Editing a company's Meta app needs `company-edit`.

## 4. How it works

- Super Admins choose the company at the top of **Social Media**. Other users always see their own company.
- **Connect** → Facebook login (using the company's app) → choose Pages (their Instagram business account is linked automatically) and ad accounts.
- **Fetch data** pulls the last 90 days of posts, comments, insights, Messenger / Instagram conversations and boosts.
- It also pulls a snapshot of each account's **audience** (shown in the **Audience** tab, replaced on every fetch):
  - **Facebook Pages:** followers by country and city. Meta removed age and gender for Pages in 2024.
  - **Instagram:** followers and the engaged audience (people who interacted this month) by age, gender, country and city.
    Meta only returns these for accounts with at least 100 followers (or 100 engagements), and lists at most 45 countries / cities.
- For ad accounts it also splits each ad's spend, impressions, reach and clicks by **age & gender, country, placement and device**
  (the **Breakdown** card in the **Boosts** tab; click the chart icon on an ad to see that ad alone).
  The breakdowns and audience settings are in `config/meta.php` (`demographics`, `ad_breakdowns`).
- If Meta rejects something, the fetch continues and the account shows **"Last fetch had warnings"**.

### What each fetch reads

| Platform | Data |
|----------|------|
| Facebook Page | Posts (reactions, comments, shares, reach, views, clicks; for videos: views, average and total watch time), Reels (plays, replays, watch time), stories (views), daily reach / views / profile views / new followers / unfollows / video views and watch time, followers by country and city, Messenger, lead form entries (`META_LEADS`) |
| Instagram | Posts and reels (likes, comments, reach, views, saves, shares; posts: profile visits and new followers; reels: average and total watch time), stories (reach, views, replies, shares, taps forward / back, exits), daily reach, new followers, unfollows, profile views and link taps (when Meta gives them), contact button taps by button, reach from followers vs non-followers, followers / engaged / reached audience, followers online by hour, posts that tag the account, competitors, hashtags, DMs |
| Meta ad account | Amount spent, balance, spending limit, status; per ad: spend, impressions, reach, clicks, frequency, results (link clicks, landing page views, leads, purchases and their value, adds to cart, messaging conversations), video plays / ThruPlays / 25-100% watched / average watch time, quality / engagement / conversion rankings, creative (picture, text, headline, button), budget, bid strategy, end date, targeting; results day by day; splits by age & gender, country, region, placement, device, hour |

### Stories

A story and its numbers disappear 24 hours after it's posted. Besides each fetch,
`php artisan social:stories` reads the live stories of every Page and Instagram account; it is
scheduled every hour (`routes/console.php`), so `php artisan schedule:run` must run every minute
(the same scheduler as the BSB checks).

### Trial reels

Meta's API doesn't say which reels are trial reels. Trial reels are shown to non-followers only,
so a reel Instagram reports as **not shared to the feed** counts as a trial reel. Anyone with
`social-sync` can correct it in the post's details (**Mark as trial reel** / **Not a trial reel**);
the hand-set value is kept on every fetch. The Posts tab filters **Reels**, **Trial reels** and **Stories**.

### Listening tab (Instagram)

- **Tagged and mentioned:** posts where other accounts tagged the account come with each fetch.
  @mentions in captions and comments only arrive through Meta's webhook (section 5).
- **Competitors:** add a public business or creator account's username. Each fetch reads its
  followers, post count and last 25 posts (Business Discovery); follower changes build up from the
  day it is added. Private and personal accounts can't be read.
- **Hashtags:** each fetch reads a hashtag's top posts and those of the last 24 hours (kept 30 days).
  Instagram allows 30 different hashtags per account in any 7 days.

## 5. Instagram @mentions webhook

**Listening → Set up @mentions** (needs `social-connect`) shows the company's callback URL,
`{APP_URL}/api/webhooks/meta/{key}`, and its verify token. In the Meta app dashboard: **Webhooks →
Instagram → Subscribe to this object** with that URL and token, then subscribe to the **mentions**
field. Deliveries must be signed with the app secret (`X-Hub-Signature-256`), and the app must be
live; Meta only calls public HTTPS addresses.

## 6. Token lifetimes

- Page / Instagram access doesn't expire unless the person changes their password, removes the app, or loses access to the Page.
- **Ad account access expires after ~60 days.** Click **Connect** again to renew it.
- **Changing a company's App ID/Secret** invalidates existing connections. Click **Connect** again afterwards.
