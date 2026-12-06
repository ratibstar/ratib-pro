(function () {
  var root = document.documentElement;
  var saved = localStorage.getItem('rateb-theme') || 'light';
  root.dataset.theme = saved === 'dark' ? 'dark' : 'light';

  function setTheme() {
    var dark = root.dataset.theme === 'dark';
    root.dataset.theme = dark ? 'light' : 'dark';
    localStorage.setItem('rateb-theme', root.dataset.theme);
    var button = document.getElementById('theme');
    if (button) button.textContent = dark ? '☾' : '☀';
  }

  var themeButton = document.getElementById('theme');
  if (themeButton) {
    themeButton.textContent = saved === 'dark' ? '☀' : '☾';
    themeButton.onclick = setTheme;
  }

  var siteBar = document.querySelector('.site-bar');
  var navToggle = document.querySelector('[data-nav-toggle]');
  if (siteBar && navToggle) {
    navToggle.addEventListener('click', function () {
      var open = siteBar.classList.toggle('nav-open');
      navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    siteBar.querySelectorAll('.site-nav a, .site-nav button').forEach(function (link) {
      link.addEventListener('click', function () {
        siteBar.classList.remove('nav-open');
        navToggle.setAttribute('aria-expanded', 'false');
      });
    });
  }
  if (siteBar) {
    var barRaised = false;
    var raiseBar = function () {
      var next = window.scrollY > 8;
      if (next !== barRaised) {
        barRaised = next;
        siteBar.classList.toggle('is-raised', next);
      }
    };
    window.addEventListener('scroll', raiseBar, { passive: true });
    raiseBar();
  }

  var dict = {
    en: {
      dashboard: 'Dashboard',
      new_campaign: 'New Campaign',
      new_campaign_button: '+ New Campaign',
      logout: 'Logout',
      campaign_details: 'CAMPAIGN DETAILS',
      product: 'Product / Service',
      price: 'Price',
      campaign_language: 'Campaign language',
      lang_auto: 'Let RATEB choose',
      lang_ar: 'Arabic',
      lang_en: 'English',
      lang_bilingual: 'Arabic and English',
      idea_title: 'What do you want to market today?',
      idea_lead: 'Describe the idea in your own words.',
      idea_placeholder: 'Example: I have a new fragrance and I want to launch it in Riyadh and increase WhatsApp sales.',
      idea_submit: '✨ Build my campaign',
      idea_attach: '＋ Add photos or a video',
      idea_optional: 'Attachments are optional. You can continue without files.',
      understood_title: 'I understood your idea',
      confirm_start: '🚀 Approve and start',
      reading_title: 'RATEB is understanding your idea...',
      read_product: 'Understanding the product',
      read_objective: 'Understanding the objective',
      read_audience: 'Understanding the audience',
      read_media: 'Processing attached materials',
      read_direction: 'Preparing the campaign direction',
      materials_ready: 'Your uploaded materials are ready to use.',
      no_attachments: 'No files were attached.',
      direction_later: 'This comes later.',
      direction_next: 'Completes in the strategy step after you continue.',
      ask_intro: 'I understood your idea. One question is still open.',
      ask_objective: 'What should this campaign achieve?',
      ask_audience: 'Who do you want to reach?',
      edit_campaign: 'Edit campaign',
      campaign_name: 'Campaign name',
      stage_idea: 'Idea',
      stage_strategy: 'Strategy',
      stage_copy: 'Copy',
      stage_content: 'Idea & content',
      stage_images: 'Visual identity',
      stage_produce: 'Ad production',
      optional_label: 'Optional',
      images_optional_lead: 'Optional stage: generate an AI image, upload from your device, or skip to ad production.',
      skip_images: 'Skip to ad production',
      stage_voice: 'Voice',
      stage_video: 'Video',
      stage_ready: 'Your ad is ready',
      revise_idea: 'Edit',
      ask_product: 'What is the product or service?',
      ask_lead: 'Only this detail is still missing.',
      ask_continue: 'Continue',
      audience_unknown: 'Not specified',
      brief_product: 'Product',
      brief_location: 'Location',
      brief_objective: 'Goal',
      brief_audience: 'Audience',
      brief_channel: 'Channel',
      brief_channels: 'Channels',
      brief_language: 'Language',
      brief_tone: 'Brand tone',
      brief_files: 'Attached files',
      files_photos: 'photos',
      files_video: 'a video',
      files_and: 'and',
      images_not_analyzed: 'The photos were not analyzed.',
      video_not_analyzed: 'The video was not analyzed.',
      language_note: 'Campaign language is separate from the page language.',
      remove_file: 'Remove',
      idea_required: 'Write your idea first.',
      idea_long: 'The idea is too long.',
      file_type: 'This file type is not supported.',
      file_size: 'The file is larger than the limit.',
      video_one: 'You can attach one video.',
      video_long: 'The video is longer than 40 seconds.',
      video_uploading: 'Uploading the video...',
      video_shortening: 'The video is longer than 40 seconds. RATEB is shortening it.',
      video_unknown: 'The video duration could not be checked.',
      plan_images: 'The number of photos is above your plan limit.',
      credits: 'Not enough credits. Upgrade or buy credits, then try again.',
      plan_videos: 'Your plan does not include video.',
      ask_required: 'Write the product or service.',
      save_failed: 'The campaign could not be saved.',
      video_capacity_gate: 'Campaign blocked: primary plus two funded create-verified backups are required before creation.',
      target: 'Target customer',
      description: 'Description',
      generate: 'Generate AI Campaign',
      results: 'AI Results',
      no_results: 'No AI results yet. Generate the campaign above.',
      login: 'Login',
      create_account: 'Create Account',
      hero_title: 'AI Campaign Generator',
      hero_lead: 'Create marketing campaigns, social media content, WhatsApp messages and creative ideas using AI.',
      start_creating: 'Start Creating',
      feature_campaigns_title: 'AI Campaigns',
      feature_campaigns_body: 'Generate complete marketing campaign ideas from your product or service.',
      feature_social_title: 'Social Media',
      feature_social_body: 'Create ready-to-use posts and promotional content for social platforms.',
      feature_whatsapp_title: 'WhatsApp',
      feature_whatsapp_body: 'Generate promotional WhatsApp messages designed for your target customers.',
      welcome_back: 'Welcome back',
      login_lead: 'Login to your RATEB AI Campaign workspace.',
      email: 'Email',
      password: 'Password',
      login_button: 'Login',
      auth_or: 'or',
      continue_google: 'Continue with Google',
      continue_github: 'Continue with GitHub',
      continue_apple: 'Continue with Apple',
      provider_soon: 'This sign-in option is not connected yet.',
      google_failed: 'Google sign-in could not be completed.',
      no_account: "Don't have an account?",
      create_one: 'Create one',
      forgot_password: 'Forgot password?',
      forgot_title: 'Forgot password',
      forgot_lead: 'Enter the email on your account.',
      send_reset: 'Continue',
      reset_requested: 'If an account exists for that email, reset instructions were sent.',
      reset_mail_disabled: 'If an account exists for that email, reset instructions will be prepared. Email delivery is disabled on this server, so no message was sent.',
      reset_title: 'Choose a new password',
      reset_lead: 'Use at least 8 characters.',
      reset_invalid: 'This reset link is invalid or has expired.',
      save_password: 'Save password',
      reset_success: 'Your password was changed. You can log in now.',
      create_title: 'Create your account',
      register_lead: 'Start creating AI-powered marketing campaigns.',
      name: 'Name',
      create_button: 'Create Account',
      have_account: 'Already have an account?',
      invalid_login: 'Invalid email or password.',
      register_invalid: 'Please enter valid information. Password must be at least 8 characters.',
      email_taken: 'Email already registered.',
      workspace: 'AI CAMPAIGN WORKSPACE',
      welcome: 'Welcome',
      manage_lead: 'Create and manage your marketing campaigns.',
      your_campaigns: 'Your campaigns',
      open_campaign: 'Open',
      duplicate_campaign: 'Duplicate',
      copy_failed: 'The campaign could not be copied.',
      no_campaigns: 'No campaigns yet',
      no_campaigns_lead: 'Create your first campaign to get started.',
      create_campaign: 'Create Campaign',
      col_title: 'Title',
      col_product: 'Product',
      col_status: 'Status',
      col_created: 'Created',
      new_campaign_eyebrow: 'NEW CAMPAIGN',
      campaign_form_title: 'Campaign details',
      campaign_title: 'Campaign title *',
      product_required: 'Product / Service *',
      description_required: 'Description *',
      target_required: 'Target customer *',
      save_campaign: 'Save Campaign',
      generating: 'Generating campaign...',
      type_strategy: 'Campaign Strategy',
      type_headline: 'Headline',
      type_ad_copy: 'Main advertisement',
      type_short_ad: 'Short advertisement',
      type_social_posts: 'Social post',
      type_whatsapp: 'WhatsApp message',
      type_call_to_action: 'Call to action',
      type_product_description: 'Product description',
      type_video_ideas: 'Video Ideas',
      type_voiceover: 'Voice-over Script',
      type_content_plan_7_days: '7-Day Content Plan',
      media_gallery: 'Media gallery',
      provider_required: 'Provider required',
      text_available: 'Text: available',
      image_available: 'Image: available',
      voice_available: 'Voice: available',
      generate_image: 'Generate image (optional)',
      generating_image: 'RATEB is preparing the image...',
      start_images: 'Generate image (optional)',
      another_image: 'Another image',
      images_need_copy: 'Approve the copy first, then start the images.',
      images_empty: 'Optional — no image yet. Generate or attach one, or skip to voice.',
      attach_images: 'Attach images from your device (optional)',
      attach_images_button: 'Attach image',
      attach_failed: 'The image could not be attached. Use a JPG, PNG, or WEBP file within the size limit.',
      preview_image: 'Image preview',
      image_queued: 'The image provider is busy right now. Credits were returned — try again in a minute, or upload an image from your device.',
      image_providers_unavailable: 'All image providers are unavailable right now. Credits were returned — try later, or upload an image from your device.',
      image_timeout: 'Image generation timed out. No new image was saved.',
      image_failed: 'The image could not be generated.',
      video_provider_required: 'AI video generation requires a video provider. No free video API is available, and the current Groq credential has no video model.',
      no_free_video_provider: 'No free online video provider is available (or free quotas are exhausted).',
      http_429: 'The provider is busy or rate-limited. Try again later.',
      upload_image: 'Upload image',
      upload_video: 'Upload video',
      upload_audio: 'Upload audio',
      upload: 'Upload',
      generate_voice: 'Generate voice',
      generating_voice: 'RATEB is recording the voice...',
      start_voice: 'Start Voice',
      another_voice: 'Another voice',
      voice_provider: 'The voice could not be generated. Try again.',
      voice_saved: 'The voice was saved.',
      voice_empty: 'The voice reads the approved copy. Start from the Voice card.',
      voice_need_images: 'Approve the copy first, then start the voice.',
      voice_need_copy: 'Approve the copy first, then start the voice.',
      attach_video: 'Attach a video',
      attach_video_button: 'Attach video',
      video_no_provider: 'Attach a video of any length. If it is longer than 40 seconds, RATEB shortens it.',
      no_media: 'No media yet.',
      download: 'Download',
      delete: 'Delete',
      media_error_size: 'That file is too large.',
      media_error_type: 'That file type is not allowed.',
      media_error_upload: 'The file could not be saved.',
      brand_kit: 'Brand kit',
      brand_kit_title: 'Brand kit',
      brand_lead: 'These details are optional context for future campaign copy.',
      brand_saved: 'Brand kit saved.',
      brand_name: 'Brand name',
      brand_tone: 'Tone of voice',
      brand_contact: 'Contact information',
      brand_language: 'Preferred language',
      brand_primary: 'Primary color',
      brand_secondary: 'Secondary color',
      brand_logo: 'Logo',
      save_brand: 'Save brand kit',
      objective: 'Objective',
      budget: 'Budget',
      start_date: 'Start date',
      end_date: 'End date',
      dates: 'Dates',
      progress: 'Progress',
      campaign_workspace: 'Campaign workspace',
      save_changes: 'Save changes',
      strategy_heading: 'AI-generated strategy',
      no_strategy: 'No strategy yet. Build it from the campaign brief.',
      brief_title: 'Campaign brief',
      brief_idea: 'Idea',
      brief_tone: 'Tone',
      edit_lead: 'Write the new description or the change you want',
      edit_placeholder: 'Write the campaign description directly, or for example: change the location to Jeddah',
      edit_example: 'Write the new description directly, or request a specific change such as: change the location to Jeddah.',
      update_idea: 'Update the idea',
      updating_idea: 'Updating the idea...',
      strategy_title: 'Campaign strategy',
      strategy_positioning: 'Positioning',
      strategy_core_message: 'Core message',
      strategy_audience: 'Audience',
      strategy_channels: 'Suggested channels',
      strategy_tone: 'Tone',
      strategy_creative_direction: 'Creative direction',
      strategy_call_to_action: 'Call to action',
      strategy_approved: 'Approved',
      start_strategy: 'Start Strategy',
      build_strategy: 'Start Strategy',
      approve_strategy: 'Approve Strategy',
      regenerate: 'Regenerate',
      start_copy: 'Generate Copy',
      regenerate_copy: 'Regenerate',
      generating_strategy: 'RATEB is writing the strategy...',
      generating_copy: 'RATEB is writing the copy...',
      write_slow: 'Writing took too long. Try again.',
      regen_confirm: 'This replaces the approved result. Continue?',
      copy_title: 'Campaign copy',
      copy_locked: 'Approve the strategy first, then RATEB writes the copy.',
      no_copy: 'Copy is ready to write from the approved strategy.',
      write_copy: 'Generate Copy',
      copy_button: 'Copy',
      copy_draft: 'Draft',
      copy_approved: 'Approved',
      approve_output: 'Approve',
      copied: 'Copied',
      copy_failed: 'Could not copy',
      state_done: 'Done',
      state_progress: 'In progress',
      state_open: 'Ready to start',
      state_next: 'Next step',
      state_locked: 'Not available',
      stage_images_next: 'Optional — approve the copy first, then generate or skip images.',
      stage_voice_next: 'Approve the copy first, then generate voice here.',
      stage_video_locked: 'Video generation is not available in this stage.',
      stage_ready_next: 'The ready campaign comes after the earlier stages are complete.',
      stage_ready_done: 'The earlier stages are complete. Assembling the ready campaign is the next step, and it is not built yet.',
      status_draft: 'Draft',
      status_in_progress: 'In Progress',
      status_ready: 'Approved & Ready',
      status_completed: 'Completed',
      status_cancelled: 'Cancelled',
      status_expired: 'Expired',
      content_planner: 'Content planner',
      item_title: 'Content title',
      item_body: 'Content',
      planner_status: 'Planner status',
      approval_status: 'Approval',
      add_content: 'Add content',
      no_items: 'No content items yet.',
      assign_date: 'Assign to date',
      add_to_calendar: 'Add to calendar',
      planner_draft: 'Draft',
      planner_review: 'Review',
      planner_approved: 'Approved',
      planner_scheduled: 'Scheduled',
      planner_published: 'Published',
      approval_draft: 'Draft',
      approval_approved: 'Approved',
      approval_rejected: 'Rejected',
      save_variation: 'Save current copy as a variation',
      generate_variation: 'Generate another variation',
      generating_variation: 'Generating variation...',
      variations: 'Content variations',
      no_variations: 'No saved variations yet.',
      tab_overview: 'Overview',
      tab_ai: 'AI Content',
      tab_media: 'Media',
      tab_planner: 'Planner',
      tab_variations: 'Variations',
      tab_brand: 'Brand',
      open_ai: 'Open AI content',
      kpi_outputs: 'AI outputs',
      kpi_media: 'Media files',
      kpi_items: 'Planner items',
      kpi_variations: 'Variations',
      not_set: 'Not set',
      section_basics: 'Basics',
      section_offer: 'Audience and offer',
      section_schedule: 'Schedule',
      form_lead: 'Add the campaign details. You can generate content after saving.',
      brand_panel_lead: 'Brand name, logo, colors, language, and tone are saved in the brand kit and used as optional context for later copy.',
      open_brand: 'Open brand kit',
      studio_headline: 'Turn your idea into a complete marketing campaign with AI',
      studio_lead: 'Strategy, ad copy, social posts, uploaded campaign images, Saudi Arabic voice, and short video — in one creative studio.',
      studio_cta: 'Start a new campaign',
      studio_flow_label: 'How a campaign comes together',
      flow_idea: 'Idea',
      flow_copy: 'Copy',
      flow_images: 'Images',
      flow_voice: 'Voice',
      flow_video: 'Video',
      flow_ready: 'Ready campaign',
      showcase_label: 'What you can create',
      show_strategy_title: 'AI campaign strategy',
      show_strategy_body: 'A clear plan for the offer, audience, and message.',
      show_copy_title: 'Ad copy',
      show_copy_body: 'Ready lines for ads, landing pages, and offers.',
      show_social_title: 'Social posts',
      show_social_body: 'Posts shaped for the platforms your customers use.',
      show_images_title: 'Campaign images',
      show_images_body: 'Attach your product photos and campaign visuals.',
      show_voice_title: 'Saudi Arabic voice',
      show_voice_body: 'A natural Saudi Arabic voice-over from your script.',
      show_video_title: 'Short video',
      show_video_body: 'Build a short campaign video from your images and voice, or upload your own.',
      show_planner_title: 'Content planner',
      show_planner_body: 'Dates, drafts, and approvals for what goes live next.',
      home_how: 'See how it works',
      nav_how: 'How it works',
      nav_samples: 'Examples',
      nav_pricing: 'Pricing',
      nav_create: 'What it creates',
      gallery_title: 'See what RATEB AI can make',
      gallery_note: 'Examples of the formats RATEB AI helps you prepare.',
      nav_contact: 'Contact',
      nav_privacy: 'Privacy',
      nav_terms: 'Terms',
      nav_account: 'My account',
      credit_points_short: 'pts',
      account_credit_hint: 'Not separate wallets — an estimate of what your points cover. Same balance for every action: image 10 pts, video 20, voice 15.',
      account_menu_profile: 'Personal profile',
      nav_billing: 'Billing',
      account_title: 'My account',
      account_lead: 'Your sign-in details. Email stays fixed; you can update your name and password.',
      account_email_note: 'To change email, contact support from the contact page.',
      account_save_name: 'Save name',
      account_password_title: 'Password',
      account_current_password: 'Current password',
      account_new_password: 'New password',
      account_confirm_password: 'Confirm password',
      account_save_password: 'Update password',
      account_saved: 'Name saved.',
      account_password_saved: 'Password updated.',
      account_name_invalid: 'Enter a valid name.',
      account_password_current: 'Current password is incorrect.',
      account_password_short: 'New password needs at least 8 characters.',
      account_password_match: 'Password confirmation does not match.',
      account_set_password_lead: 'You signed in with an external provider. You can set a password for email login.',
      account_save_failed: 'Could not save. Try again.',
      footer_copy: '© RATEB AI. Campaign workspace for Saudi marketers.',
      contact_title: 'How can we help?',
      contact_lead: 'For account, campaign, or plan questions, send a message and we will reply by email.',
      contact_message: 'Message',
      contact_send: 'Send message',
      privacy_title: 'Privacy policy',
      terms_title: 'Terms of use',
      play_example: 'Play example',
      demo_close: 'Close',
      sample_title: 'Examples you can view and hear',
      sample_photos: 'Pictures',
      sample_videos: 'Videos',
      sample_voices: 'Voices',
      voice_search: 'Search by name',
      voice_country: 'Choose a country',
      voice_dialect: 'Choose a dialect',
      voice_calm: 'Calm voice',
      voice_warm: 'Warm voice',
      voice_clear: 'Clear voice',
      voice_deep: 'Deep voice',
      video_product: 'Product film',
      video_social: 'Hospitality film',
      video_story: 'Vertical story',
      demo_example: 'Example',
      flow_strategy: 'Strategy',
      workspace_title: 'The real campaign workspace',
      formats_title: 'Formats your campaign can speak in',
      home_create_title: 'What can RATEB AI create?',
      pricing_title: 'Plans',
      plan_free: 'Free trial',
      plan_free_credits: 'welcoming credits',
      plan_free_text: 'Text modules',
      plan_free_image: 'Upload campaign images',
      plan_upgrade: 'Saudi voice and two short videos a month included',
      plan_starter: 'Starter',
      plan_month: 'SAR / month',
      plan_starter_credits: 'credits',
      plan_starter_platforms: 'All platforms unlocked',
      plan_starter_ratios: 'Flexible image ratios',
      plan_starter_voice: '3 voice tones',
      plan_pro: 'Pro',
      plan_pro_credits: 'credits',
      plan_pro_text: 'Unlimited text variations',
      plan_pro_board: 'Full structured storyboard',
      plan_pro_priority: 'Priority generation',
      plan_cta: 'Subscribe now',
      sample_ad: 'A quiet evening fragrance, with a soft oud note.',
      sample_social: 'Hosting is easier now. Order today, delivery in Riyadh.',
      sample_wa: 'Hello. This weekend’s hosting bundle is on offer. Shall I send the details?',
      sample_story: 'Today’s offer',
      sample_product: 'Hospitality set',
      sample_card: 'Campaign brief',
      format_instagram: 'Instagram',
      format_tiktok: 'TikTok',
      format_whatsapp: 'WhatsApp',
      format_stories: 'Stories',
      format_feed: 'Feed ad',
      format_product: 'Product ad',
      format_short: 'Short video',
      delete_campaign: 'Delete campaign',
      delete_warning: 'This permanently removes the campaign, its text, planner items, variations, and media files.',
      delete_confirm_button: 'Delete permanently',
      campaign_deleted: 'Campaign deleted.',
      delete_failed: 'The campaign could not be deleted.',
      delete_files_failed: 'The campaign record was removed, but some of its files could not be deleted.'
    },
    ar: {
      dashboard: 'لوحة التحكم',
      new_campaign: 'حملة جديدة',
      new_campaign_button: '+ حملة جديدة',
      logout: 'تسجيل الخروج',
      campaign_details: 'تفاصيل الحملة',
      product: 'المنتج / الخدمة',
      price: 'السعر',
      campaign_language: 'لغة الحملة',
      lang_auto: 'خل رَتِّب يختار',
      lang_ar: 'العربية',
      lang_en: 'الإنجليزية',
      lang_bilingual: 'العربية والإنجليزية',
      idea_title: 'وش تبي تسوّق اليوم؟',
      idea_lead: 'اكتب فكرتك بطريقتك...',
      idea_placeholder: 'مثال: عندي عطر جديد وأبغى أطلقه في الرياض وأزيد مبيعات الواتساب.',
      idea_submit: '✨ ابنِ حملتي',
      idea_attach: '＋ أضف صورًا أو فيديو',
      idea_optional: 'المرفقات اختيارية. تقدر تكمل بدون ملفات.',
      understood_title: 'فهمت فكرتك 👌',
      confirm_start: '🚀 اعتمد وابدأ',
      reading_title: 'رَتِّب يفهم فكرتك...',
      read_product: 'فهم المنتج',
      read_objective: 'فهم الهدف',
      read_audience: 'فهم الجمهور',
      read_media: 'تجهيز المواد المرفقة',
      read_direction: 'تجهيز اتجاه الحملة',
      materials_ready: 'موادك جاهزة للاستخدام.',
      no_attachments: 'ما فيه مرفقات.',
      direction_later: 'هذا يجهز لاحقًا.',
      direction_next: 'يُكتمل في خطوة الاستراتيجية بعد المتابعة.',
      ask_intro: 'فهمت فكرتك. باقي سؤال واحد.',
      ask_objective: 'وش تبي تحقق من هالحملة؟',
      ask_audience: 'مين تبي يوصل له هذا المنتج؟',
      edit_campaign: 'تعديل الحملة',
      campaign_name: 'اسم الحملة',
      stage_idea: 'الفكرة',
      stage_strategy: 'الاستراتيجية',
      stage_copy: 'النص',
      stage_content: 'الفكرة والمحتوى',
      stage_images: 'الهوية البصرية',
      stage_produce: 'إنتاج الإعلان',
      optional_label: 'اختياري',
      images_optional_lead: 'مرحلة اختيارية: ولّد صورة بالذكاء أو ارفع من جهازك، أو تخطَّ إلى إنتاج الإعلان.',
      skip_images: 'تخطَّ إلى إنتاج الإعلان',
      stage_voice: 'الصوت',
      stage_video: 'الفيديو',
      stage_ready: 'إعلانك جاهز',
      revise_idea: 'تعديل',
      ask_product: 'وش المنتج أو الخدمة؟',
      ask_lead: 'باقي هالمعلومة فقط.',
      ask_continue: 'متابعة',
      audience_unknown: 'غير محدد',
      brief_product: 'المنتج',
      brief_location: 'الموقع',
      brief_objective: 'الهدف',
      brief_audience: 'الجمهور',
      brief_channel: 'القناة',
      brief_channels: 'القنوات',
      brief_language: 'اللغة',
      brief_tone: 'نبرة العلامة',
      brief_files: 'المواد المرفقة',
      files_photos: 'صور',
      files_video: 'فيديو',
      files_and: 'و',
      images_not_analyzed: 'ما تم تحليل الصور.',
      video_not_analyzed: 'ما تم تحليل الفيديو.',
      language_note: 'لغة الحملة مستقلة عن لغة الصفحة.',
      remove_file: 'حذف',
      idea_required: 'اكتب فكرتك أولًا.',
      idea_long: 'الفكرة طويلة.',
      file_type: 'نوع الملف غير مدعوم.',
      file_size: 'حجم الملف أكبر من الحد.',
      video_one: 'يمكن إرفاق فيديو واحد.',
      video_long: 'الفيديو أطول من ٤٠ ثانية.',
      video_uploading: 'جاري رفع الفيديو...',
      video_shortening: 'الفيديو أطول من ٤٠ ثانية. رَتِّب يختصره الآن.',
      video_unknown: 'تعذر التحقق من مدة الفيديو.',
      plan_images: 'عدد الصور يتجاوز حد خطتك.',
      plan_videos: 'خطتك لا تسمح بفيديو.',
      credits: 'رصيد النقاط غير كافٍ. رقِّ الباقة أو اشترِ نقاطًا ثم أعد المحاولة.',
      ask_required: 'اكتب المنتج أو الخدمة.',
      save_failed: 'تعذر حفظ الحملة.',
      video_capacity_gate: 'الحملة موقوفة: يلزم مزوّد أساسي ونسخ احتياطية مموّلة وجاهزة قبل الإنشاء.',
      target: 'العميل المستهدف',
      description: 'الوصف',
      generate: 'توليد الحملة بالذكاء الاصطناعي',
      results: 'نتائج الذكاء الاصطناعي',
      no_results: 'لا توجد نتائج بعد. اضغط توليد الحملة أعلاه.',
      login: 'تسجيل الدخول',
      create_account: 'إنشاء حساب',
      hero_title: 'مولد الحملات بالذكاء الاصطناعي',
      hero_lead: 'أنشئ حملات تسويقية ومحتوى لوسائل التواصل ورسائل واتساب وأفكاراً إبداعية باستخدام الذكاء الاصطناعي.',
      start_creating: 'ابدأ الإنشاء',
      feature_campaigns_title: 'حملات الذكاء الاصطناعي',
      feature_campaigns_body: 'ولّد أفكار حملات تسويقية كاملة من منتجك أو خدمتك.',
      feature_social_title: 'وسائل التواصل',
      feature_social_body: 'أنشئ منشورات جاهزة ومحتوى ترويجياً للمنصات الاجتماعية.',
      feature_whatsapp_title: 'واتساب',
      feature_whatsapp_body: 'ولّد رسائل واتساب ترويجية موجهة لعملائك.',
      welcome_back: 'مرحباً بعودتك',
      login_lead: 'سجّل الدخول إلى مساحة حملات رَتِّب إيه آي.',
      email: 'البريد الإلكتروني',
      password: 'كلمة المرور',
      login_button: 'تسجيل الدخول',
      auth_or: 'أو',
      continue_google: 'المتابعة عبر قوقل',
      continue_github: 'المتابعة عبر GitHub',
      continue_apple: 'المتابعة عبر Apple',
      provider_soon: 'خيار الدخول هذا غير مربوط بعد.',
      google_failed: 'تعذر إكمال الدخول عبر قوقل.',
      no_account: 'ليس لديك حساب؟',
      create_one: 'أنشئ حساباً',
      forgot_password: 'نسيت كلمة المرور؟',
      forgot_title: 'نسيت كلمة المرور',
      forgot_lead: 'أدخل البريد المسجل في حسابك.',
      send_reset: 'متابعة',
      reset_requested: 'إذا كان هناك حساب لهذا البريد فقد أُرسلت تعليمات الاستعادة.',
      reset_mail_disabled: 'إذا كان هناك حساب لهذا البريد فستُجهَّز تعليمات الاستعادة. إرسال البريد معطّل على الخادم، لذلك لم تُرسل أي رسالة.',
      reset_title: 'اختر كلمة مرور جديدة',
      reset_lead: 'استخدم 8 أحرف على الأقل.',
      reset_invalid: 'رابط الاستعادة غير صالح أو انتهت صلاحيته.',
      save_password: 'حفظ كلمة المرور',
      reset_success: 'تم تغيير كلمة المرور. يمكنك تسجيل الدخول الآن.',
      create_title: 'أنشئ حسابك',
      register_lead: 'ابدأ بإنشاء حملات تسويقية بالذكاء الاصطناعي.',
      name: 'الاسم',
      create_button: 'إنشاء الحساب',
      have_account: 'لديك حساب بالفعل؟',
      invalid_login: 'البريد الإلكتروني أو كلمة المرور غير صحيحة.',
      register_invalid: 'أدخل بيانات صحيحة. يجب أن تكون كلمة المرور 8 أحرف على الأقل.',
      email_taken: 'هذا البريد مسجّل مسبقاً.',
      workspace: 'مساحة الحملات',
      welcome: 'مرحباً',
      manage_lead: 'أنشئ حملاتك التسويقية وأدرها.',
      your_campaigns: 'حملاتك',
      open_campaign: 'فتح',
      duplicate_campaign: 'تكرار',
      copy_failed: 'تعذر نسخ الحملة.',
      no_campaigns: 'لا توجد حملات بعد',
      no_campaigns_lead: 'أنشئ حملتك الأولى للبدء.',
      create_campaign: 'إنشاء حملة',
      col_title: 'العنوان',
      col_product: 'المنتج',
      col_status: 'الحالة',
      col_created: 'تاريخ الإنشاء',
      new_campaign_eyebrow: 'حملة جديدة',
      campaign_form_title: 'تفاصيل الحملة',
      campaign_title: 'عنوان الحملة *',
      product_required: 'المنتج / الخدمة *',
      description_required: 'الوصف *',
      target_required: 'العميل المستهدف *',
      save_campaign: 'حفظ الحملة',
      generating: 'جاري توليد الحملة...',
      type_strategy: 'استراتيجية الحملة',
      type_headline: 'العنوان',
      type_ad_copy: 'الإعلان الرئيسي',
      type_short_ad: 'الإعلان القصير',
      type_social_posts: 'منشور التواصل',
      type_whatsapp: 'رسالة واتساب',
      type_call_to_action: 'الدعوة إلى الإجراء',
      type_product_description: 'وصف المنتج',
      type_video_ideas: 'أفكار الفيديو',
      type_voiceover: 'نص التعليق الصوتي',
      type_content_plan_7_days: 'خطة محتوى لسبعة أيام',
      media_gallery: 'معرض الوسائط',
      provider_required: 'مزود مطلوب',
      text_available: 'النص: متاح',
      image_available: 'الصورة: متاحة',
      voice_available: 'الصوت: متاح',
      generate_image: 'توليد صورة (اختياري)',
      generating_image: 'رَتِّب يجهّز الصورة...',
      start_images: 'توليد صورة (اختياري)',
      another_image: 'صورة أخرى',
      images_need_copy: 'اعتمد النص أولًا، ثم ابدأ الصور.',
      images_empty: 'اختياري — لم تُولَّد صورة بعد. ابدأ التوليد أو أرفق صورة، أو تخطَّ للصوت.',
      attach_images: 'أرفق صورًا من جهازك (اختياري)',
      attach_images_button: 'أرفق الصورة',
      attach_failed: 'تعذر إرفاق الصورة. استخدم JPG أو PNG أو WEBP بحجم مناسب.',
      preview_image: 'معاينة الصورة',
      image_queued: 'مزود الصور مزدحم حالياً. أُعيدت النقاط — حاول بعد دقيقة أو ارفع صورة من جهازك.',
      image_providers_unavailable: 'تعذر الوصول إلى جميع مزودي الصور حالياً. أُعيدت النقاط — حاول لاحقاً أو ارفع صورة من جهازك.',
      image_timeout: 'انتهت مهلة توليد الصورة. لم تُحفظ صورة جديدة.',
      image_failed: 'تعذر توليد الصورة.',
      video_provider_required: 'توليد الفيديو بالذكاء الاصطناعي يحتاج مزود فيديو. لا توجد واجهة فيديو مجانية، وبيانات Groq الحالية لا تتضمن نموذج فيديو.',
      no_free_video_provider: 'لا يوجد مزوّد فيديو أونلاين مجاني متاح حاليًا (أو انتهت الحصص المجانية).',
      http_429: 'المزوّد مشغول أو تجاوز الحد. جرّب لاحقًا.',
      upload_image: 'رفع صورة',
      upload_video: 'رفع فيديو',
      upload_audio: 'رفع صوت',
      upload: 'رفع',
      generate_voice: 'توليد التعليق الصوتي',
      generating_voice: 'رَتِّب يسجّل الصوت...',
      start_voice: 'ابدأ الصوت',
      another_voice: 'صوت آخر',
      voice_provider: 'تعذر توليد الصوت. حاول مرة أخرى.',
      voice_saved: 'تم حفظ الصوت.',
      voice_empty: 'الصوت يُقرأ من النص المعتمد. ابدأ من بطاقة الصوت.',
      voice_need_images: 'اعتمد النص أولًا، ثم ابدأ الصوت.',
      voice_need_copy: 'اعتمد النص أولًا، ثم ابدأ الصوت.',
      attach_video: 'أرفق فيديو',
      attach_video_button: 'أرفق الفيديو',
      video_no_provider: 'أرفق فيديو بأي مدة. إذا كان أطول من ٤٠ ثانية يختصره رَتِّب.',
      no_media: 'لا توجد وسائط بعد.',
      download: 'تنزيل',
      delete: 'حذف',
      media_error_size: 'حجم الملف أكبر من المسموح.',
      media_error_type: 'نوع الملف غير مسموح.',
      media_error_upload: 'تعذر حفظ الملف.',
      brand_kit: 'هوية العلامة',
      brand_kit_title: 'هوية العلامة',
      brand_lead: 'هذه البيانات سياق اختياري لتوليد محتوى الحملات لاحقاً.',
      brand_saved: 'تم حفظ هوية العلامة.',
      brand_name: 'اسم العلامة',
      brand_tone: 'نبرة الخطاب',
      brand_contact: 'بيانات التواصل',
      brand_language: 'اللغة المفضلة',
      brand_primary: 'اللون الأساسي',
      brand_secondary: 'اللون الثانوي',
      brand_logo: 'الشعار',
      save_brand: 'حفظ هوية العلامة',
      objective: 'الهدف',
      budget: 'الميزانية',
      start_date: 'تاريخ البداية',
      end_date: 'تاريخ النهاية',
      dates: 'التواريخ',
      progress: 'التقدم',
      campaign_workspace: 'مساحة الحملة',
      save_changes: 'حفظ التغييرات',
      strategy_heading: 'الاستراتيجية المولدة',
      no_strategy: 'ما فيه استراتيجية بعد. ابنِها من ملخص الحملة.',
      brief_title: 'ملخص الحملة',
      brief_idea: 'الفكرة',
      brief_tone: 'النبرة',
      edit_lead: 'اكتب الوصف الجديد أو التغيير الذي تبيه',
      edit_placeholder: 'اكتب وصف الحملة مباشرة، أو مثال: غيّر الموقع إلى جدة',
      edit_example: 'اكتب الوصف الجديد مباشرة، أو اطلب تغييراً محدداً مثل: غيّر الموقع إلى جدة.',
      update_idea: 'حدّث الفكرة',
      updating_idea: 'رَتِّب يحدّث الفكرة...',
      strategy_title: 'استراتيجية الحملة',
      strategy_positioning: 'الفكرة الرئيسية',
      strategy_core_message: 'الرسالة الأساسية',
      strategy_audience: 'الجمهور',
      strategy_channels: 'القنوات المقترحة',
      strategy_tone: 'النبرة',
      strategy_creative_direction: 'الاتجاه الإبداعي',
      strategy_call_to_action: 'الدعوة إلى الإجراء',
      strategy_approved: 'معتمدة',
      start_strategy: 'ابدأ الاستراتيجية',
      build_strategy: 'ابدأ الاستراتيجية',
      approve_strategy: 'اعتماد الاستراتيجية',
      regenerate: 'إعادة توليد',
      start_copy: 'ابدأ كتابة الإعلان',
      regenerate_copy: 'إعادة توليد',
      generating_strategy: 'رَتِّب يكتب الاستراتيجية...',
      generating_copy: 'رَتِّب يكتب النصوص...',
      write_slow: 'الكتابة تأخرت. حاول مرة أخرى.',
      regen_confirm: 'هذا يستبدل النتيجة المعتمدة. تبي تكمل؟',
      copy_title: 'نصوص الحملة',
      copy_locked: 'اعتمد الاستراتيجية أولًا، ثم يكتب رَتِّب النصوص.',
      no_copy: 'النصوص جاهزة للكتابة من الاستراتيجية المعتمدة.',
      write_copy: 'ابدأ كتابة الإعلان',
      copy_button: 'نسخ',
      copy_draft: 'مسودة',
      copy_approved: 'معتمد',
      approve_output: 'اعتماد',
      copied: 'تم النسخ',
      copy_failed: 'تعذر النسخ',
      state_done: 'مكتملة',
      state_progress: 'قيد الإعداد',
      state_open: 'جاهزة للبدء',
      state_next: 'الخطوة التالية',
      state_locked: 'غير متاحة',
      stage_images_next: 'اختياري — اعتمد النص أولاً، ثم ولّد الصور أو تخطَّها.',
      stage_voice_next: 'اعتمد النص أولاً، ثم ولّد الصوت هنا.',
      stage_video_locked: 'توليد الفيديو غير متاح في هذه المرحلة.',
      stage_ready_next: 'الحملة الجاهزة تأتي بعد اكتمال المراحل السابقة.',
      stage_ready_done: 'المراحل السابقة مكتملة. تجميع الحملة الجاهزة هو الخطوة التالية، ولم يُجهَّز بعد.',
      status_draft: 'مسودة',
      status_in_progress: 'قيد التنفيذ',
      status_ready: 'جاهزة ومعتمدة',
      status_completed: 'مكتملة',
      status_cancelled: 'ملغاة',
      status_expired: 'منتهية',
      content_planner: 'مخطط المحتوى',
      item_title: 'عنوان المحتوى',
      item_body: 'المحتوى',
      planner_status: 'حالة المخطط',
      approval_status: 'الاعتماد',
      add_content: 'إضافة محتوى',
      no_items: 'لا توجد عناصر محتوى بعد.',
      assign_date: 'تعيين لتاريخ',
      add_to_calendar: 'إضافة إلى التقويم',
      planner_draft: 'مسودة',
      planner_review: 'مراجعة',
      planner_approved: 'معتمد',
      planner_scheduled: 'مجدول',
      planner_published: 'منشور',
      approval_draft: 'مسودة',
      approval_approved: 'معتمد',
      approval_rejected: 'مرفوض',
      save_variation: 'حفظ النسخة الحالية كتنويع',
      generate_variation: 'توليد تنويع آخر',
      generating_variation: 'جاري توليد التنويع...',
      variations: 'تنويعات المحتوى',
      no_variations: 'لا توجد تنويعات محفوظة بعد.',
      tab_overview: 'نظرة عامة',
      tab_ai: 'محتوى الذكاء الاصطناعي',
      tab_media: 'الوسائط',
      tab_planner: 'المخطط',
      tab_variations: 'التنويعات',
      tab_brand: 'العلامة',
      open_ai: 'فتح محتوى الذكاء الاصطناعي',
      kpi_outputs: 'مخرجات الذكاء الاصطناعي',
      kpi_media: 'ملفات الوسائط',
      kpi_items: 'عناصر المخطط',
      kpi_variations: 'التنويعات',
      not_set: 'غير محدد',
      section_basics: 'الأساسيات',
      section_offer: 'الجمهور والعرض',
      section_schedule: 'الجدول',
      form_lead: 'أضف تفاصيل الحملة. يمكن توليد المحتوى بعد الحفظ.',
      brand_panel_lead: 'اسم العلامة والشعار والألوان واللغة والنبرة محفوظة في هوية العلامة وتُستخدم كسياق اختياري للمحتوى لاحقاً.',
      open_brand: 'فتح هوية العلامة',
      studio_headline: 'حوّل فكرتك إلى حملة تسويقية كاملة بالذكاء الاصطناعي',
      studio_lead: 'استراتيجية، نص إعلان، منشورات، صور مرفوعة للحملة، صوت عربي سعودي، وفيديو قصير — في استوديو واحد.',
      studio_cta: 'ابدأ حملة جديدة',
      studio_flow_label: 'كيف تكتمل الحملة',
      flow_idea: 'فكرة',
      flow_copy: 'محتوى',
      flow_images: 'صور',
      flow_voice: 'صوت',
      flow_video: 'فيديو',
      flow_ready: 'حملة جاهزة',
      showcase_label: 'ما يمكنك إنشاؤه',
      show_strategy_title: 'استراتيجية الحملة',
      show_strategy_body: 'خطة واضحة للعرض والجمهور والرسالة.',
      show_copy_title: 'نص الإعلان',
      show_copy_body: 'عبارات جاهزة للإعلانات والصفحات والعروض.',
      show_social_title: 'منشورات التواصل',
      show_social_body: 'منشورات مناسبة للمنصات التي يستخدمها عملاؤك.',
      show_images_title: 'صور الحملة',
      show_images_body: 'أرفق صور منتجك ومواد الحملة من جهازك.',
      show_voice_title: 'صوت عربي سعودي',
      show_voice_body: 'تعليق صوتي بلهجة سعودية طبيعية من النص.',
      show_video_title: 'فيديو قصير',
      show_video_body: 'ابنِ فيديو قصيراً من صور الحملة والصوت، أو ارفع فيديوك.',
      show_planner_title: 'مخطط المحتوى',
      show_planner_body: 'تواريخ ومسودات واعتماد لما يُنشر لاحقاً.',
      home_how: 'شاهد كيف يعمل',
      nav_how: 'كيف يعمل',
      nav_samples: 'أمثلة',
      nav_pricing: 'الباقات والأسعار',
      nav_create: 'ماذا ينشئ',
      gallery_title: 'شاهد ماذا يمكن لـ رَتِّب إيه آي أن يصنع',
      gallery_note: 'أمثلة على الصيغ التي يجهّزها رَتِّب إيه آي.',
      nav_contact: 'تواصل',
      nav_privacy: 'الخصوصية',
      nav_terms: 'الشروط',
      nav_account: 'حسابي',
      credit_points_short: 'نقاط',
      account_credit_hint: 'ليست أرصدة منفصلة — تقدير مما يكفي نقاطك. كل توليد يخصم من نفس الرصيد: صورة 10 نقطة، فيديو 20، صوت 15.',
      account_menu_profile: 'الملف الشخصي',
      nav_billing: 'الفوترة',
      account_title: 'حسابي',
      account_lead: 'بيانات الدخول الخاصة بك. البريد ثابت؛ يمكنك تحديث الاسم وكلمة المرور.',
      account_email_note: 'لتغيير البريد تواصل مع الدعم من صفحة التواصل.',
      account_save_name: 'حفظ الاسم',
      account_password_title: 'كلمة المرور',
      account_current_password: 'كلمة المرور الحالية',
      account_new_password: 'كلمة المرور الجديدة',
      account_confirm_password: 'تأكيد كلمة المرور',
      account_save_password: 'تحديث كلمة المرور',
      account_saved: 'تم حفظ الاسم.',
      account_password_saved: 'تم تحديث كلمة المرور.',
      account_name_invalid: 'اكتب اسماً صالحاً.',
      account_password_current: 'كلمة المرور الحالية غير صحيحة.',
      account_password_short: 'كلمة المرور الجديدة تحتاج 8 أحرف على الأقل.',
      account_password_match: 'تأكيد كلمة المرور غير متطابق.',
      account_set_password_lead: 'حسابك دخل عبر مزود خارجي. يمكنك تعيين كلمة مرور للدخول بالبريد.',
      account_save_failed: 'تعذر الحفظ. حاول مرة أخرى.',
      footer_copy: '© رَتِّب إيه آي. مساحة حملات للمسوّقين في السعودية.',
      contact_title: 'كيف نساعدك؟',
      contact_lead: 'للاستفسارات عن الحساب أو الحملات أو الباقات، أرسل رسالتك وسنرد عبر البريد.',
      contact_message: 'الرسالة',
      contact_send: 'أرسل الرسالة',
      privacy_title: 'سياسة الخصوصية',
      terms_title: 'شروط الاستخدام',
      play_example: 'تشغيل المثال',
      demo_close: 'إغلاق',
      sample_title: 'أمثلة للمشاهدة والاستماع',
      sample_photos: 'الصور',
      sample_videos: 'الفيديو',
      sample_voices: 'الأصوات',
      voice_search: 'ابحث بالاسم',
      voice_country: 'اختر الدولة',
      voice_dialect: 'اختر اللهجة',
      voice_calm: 'صوت هادئ',
      voice_warm: 'صوت دافئ',
      voice_clear: 'صوت واضح',
      voice_deep: 'صوت عميق',
      video_product: 'فيلم المنتج',
      video_social: 'فيلم الضيافة',
      video_story: 'قصة عمودية',
      demo_example: 'مثال',
      flow_strategy: 'استراتيجية',
      workspace_title: 'مساحة الحملة كما تعمل فعلاً',
      formats_title: 'قوالب تتحدث بها الحملة',
      home_create_title: 'ماذا يستطيع رَتِّب إيه آي أن يصنع؟',
      pricing_title: 'الباقات',
      plan_free: 'الباقة التجريبية',
      plan_free_credits: 'نقطة ترحيبية',
      plan_free_text: 'وحدات النص',
      plan_free_image: 'رفع صور الحملة',
      plan_upgrade: 'الصوت السعودي وفيديوين قصيرين شهريًا متاحة',
      plan_starter: 'باقة الانطلاق',
      plan_month: 'ر.س / شهر',
      plan_starter_credits: 'نقطة',
      plan_starter_platforms: 'كل المنصات مفتوحة',
      plan_starter_ratios: 'مقاسات صور مرنة',
      plan_starter_voice: '3 نبرات صوت',
      plan_pro: 'الباقة الاحترافية',
      plan_pro_credits: 'نقطة',
      plan_pro_text: 'تنويعات نص بلا حد',
      plan_pro_board: 'لوحة مشاهد كاملة',
      plan_pro_priority: 'توليد بأولوية',
      plan_cta: 'اشترك الآن',
      sample_ad: 'عطر سهرة بلمسة عود هادئة.',
      sample_social: 'تجهيزات الضيافة صارت أسهل. اطلب اليوم والتوصيل داخل الرياض.',
      sample_wa: 'السلام عليكم، عرض نهاية الأسبوع على بكج الضيافة جاهز. أرسل لك التفاصيل؟',
      sample_story: 'عرض اليوم',
      sample_product: 'طقم ضيافة',
      sample_card: 'ملخص الحملة',
      format_instagram: 'إنستغرام',
      format_tiktok: 'تيك توك',
      format_whatsapp: 'واتساب',
      format_stories: 'ستوري',
      format_feed: 'إعلان الخلاصة',
      format_product: 'إعلان منتج',
      format_short: 'فيديو قصير',
      delete_campaign: 'حذف الحملة',
      delete_warning: 'هذا يحذف الحملة ونصها وعناصر المخطط والنسخ والملفات نهائياً.',
      delete_confirm_button: 'احذف نهائياً',
      campaign_deleted: 'تم حذف الحملة.',
      delete_failed: 'تعذر حذف الحملة.',
      delete_files_failed: 'حُذف سجل الحملة، لكن تعذر حذف بعض ملفاتها.'
    }
  };

  var langButton = document.getElementById('lang');
  var storedLang = localStorage.getItem('rateb-lang');
  var cookieLang = (document.cookie.match(/(?:^|; )rateb_ui_lang=([^;]*)/) || [])[1] || '';
  try { cookieLang = decodeURIComponent(cookieLang); } catch (err) { cookieLang = ''; }
  var language = storedLang === 'en' || storedLang === 'ar'
    ? storedLang
    : (cookieLang === 'en' || cookieLang === 'ar' ? cookieLang : 'ar');

  function applyVoiceFilters() {
    document.querySelectorAll('[data-voice-library]').forEach(function (library) {
      var searchInput = library.querySelector('[data-voice-search]');
      var countrySelect = library.querySelector('[data-voice-country]');
      var dialectSelect = library.querySelector('[data-voice-dialect]');
      if (searchInput) searchInput.placeholder = language === 'ar' ? 'ابحث بالاسم' : 'Search by name';
      if (countrySelect && countrySelect.options[0]) {
        countrySelect.options[0].textContent = language === 'ar' ? 'اختر الدولة' : 'Choose a country';
      }
      if (dialectSelect && dialectSelect.options[0]) {
        dialectSelect.options[0].textContent = language === 'ar' ? 'اختر اللهجة' : 'Choose a dialect';
      }
    });
  }

  function apply() {
    var labels = dict[language];
    document.querySelectorAll('[data-i18n]').forEach(function (node) {
      var key = node.dataset.i18n;
      if (labels[key]) node.textContent = labels[key];
    });
    document.querySelectorAll('[data-i18n-placeholder]').forEach(function (node) {
      var key = node.dataset.i18nPlaceholder;
      if (labels[key]) node.setAttribute('placeholder', labels[key]);
    });
    document.querySelectorAll('[data-ask="audience"]').forEach(function (node) {
      var product = node.getAttribute('data-product') || '';
      node.textContent = language === 'ar'
        ? 'مين تبي يوصل له ' + (product || 'هذا المنتج') + '؟'
        : 'Who do you want to reach' + (product ? ' with ' + product : '') + '?';
    });
    document.querySelectorAll('[data-credit-afford]').forEach(function (node) {
      var images = node.getAttribute('data-images') || '0';
      var videos = node.getAttribute('data-videos') || '0';
      node.textContent = language === 'ar'
        ? 'يكفي تقريباً ' + images + ' صور أو ' + videos + ' فيديوهات'
        : 'Enough for about ' + images + ' images or ' + videos + ' videos';
    });
    document.querySelectorAll('[data-credit-summary]').forEach(function (node) {
      var balance = node.getAttribute('data-balance') || '0';
      var plan = node.getAttribute('data-plan');
      if (plan !== null) {
        node.textContent = (language === 'ar' ? 'الباقة: ' : 'Plan: ') + plan
          + ' · ' + (language === 'ar' ? 'رصيد النقاط: ' : 'Points balance: ') + balance;
      } else {
        node.textContent = (language === 'ar' ? 'رصيد النقاط: ' : 'Points balance: ') + balance;
      }
    });
    document.querySelectorAll('[data-stage-credit]').forEach(function (node) {
      var kind = node.getAttribute('data-stage-credit') || '';
      var cost = node.getAttribute('data-cost') || '0';
      if (kind === 'images') {
        if (node.classList.contains('stage-credit-line')) {
          node.textContent = language === 'ar'
            ? ('تكلفة هذه المرحلة: ' + cost + ' نقطة لكل صورة مولَّدة.')
            : ('Stage cost: ' + cost + ' points per generated image.');
        } else {
          node.innerHTML = language === 'ar'
            ? ('<strong>' + cost + ' نقطة / صورة</strong>')
            : ('<strong>' + cost + ' pts / image</strong>');
        }
      } else if (kind === 'video') {
        var story = (document.querySelector('[data-campaign-points-total]') || {}).getAttribute
          ? (document.querySelector('[data-campaign-points-total]').getAttribute('data-price-storyboard') || '20')
          : '20';
        if (node.classList.contains('stage-credit-line')) {
          node.textContent = language === 'ar'
            ? ('تكلفة الفيديو: ' + story + ' نقطة للستوري بورد + ' + cost + ' نقطة لكل 5 ثوانٍ.')
            : ('Video cost: ' + story + ' pts storyboard + ' + cost + ' pts per 5 seconds.');
        }
      } else if (kind === 'idea') {
        if (node.classList.contains('stage-credit-line')) {
          node.textContent = language === 'ar'
            ? 'توليد الفكرة مجاني. يمكنك التعديل قبل المتابعة.'
            : 'Idea generation is free. Edit before continuing.';
        } else {
          node.innerHTML = '<strong>' + (language === 'ar' ? 'مجاني' : 'Free') + '</strong>';
        }
      } else if (kind === 'strategy' || kind === 'copy') {
        if (node.classList.contains('stage-credit-line')) {
          node.textContent = language === 'ar'
            ? ('تكلفة ' + (kind === 'copy' ? 'النص الإعلاني' : 'الاستراتيجية') + ': ' + cost + ' نقاط — المعاينة مجانية والخصم عند اعتماد الحملة فقط.')
            : ((kind === 'copy' ? 'Ad copy' : 'Strategy') + ' cost: ' + cost + ' points — preview is free; charged only on campaign approval.');
        } else {
          node.innerHTML = '<strong>' + cost + (language === 'ar' ? ' نقطة' : ' pts') + '</strong>';
        }
      } else if (kind === 'content') {
        node.innerHTML = language === 'ar'
          ? ('<strong>الفكرة مجانية</strong><span>استراتيجية ' + cost + ' · نص ' + cost + '</span>')
          : ('<strong>Idea free</strong><span>Strategy ' + cost + ' · Copy ' + cost + '</span>');
      } else if (kind === 'produce') {
        var box = document.querySelector('[data-campaign-points-total]');
        var voiceMin = box ? (box.getAttribute('data-price-voice-min') || '5') : '5';
        var storyP = box ? (box.getAttribute('data-price-storyboard') || '20') : '20';
        node.innerHTML = language === 'ar'
          ? ('<strong>' + voiceMin + ' صوت/د</strong><span>' + storyP + ' ستوري + ' + cost + '/5s</span>')
          : ('<strong>' + voiceMin + ' voice/min</strong><span>' + storyP + ' board + ' + cost + '/5s</span>');
      } else if (kind === 'voice') {
        if (node.classList.contains('stage-credit-line')) {
          node.textContent = language === 'ar'
            ? ('تكلفة الصوت: ' + cost + ' نقاط لكل دقيقة — المعاينة مجانية والخصم عند اعتماد الحملة فقط.')
            : ('Voice cost: ' + cost + ' points per minute — preview is free; charged only on campaign approval.');
        } else {
          node.innerHTML = '<strong>' + cost + (language === 'ar' ? ' نقطة / دقيقة' : ' pts / min') + '</strong>';
        }
      } else if (kind === 'ready') {
        node.innerHTML = '<strong>' + (language === 'ar' ? 'معاينة وتنزيل' : 'Preview & download') + '</strong>';
      }
    });
    if (typeof window.ratebRecalcCampaignPoints === 'function') {
      window.ratebRecalcCampaignPoints();
    }
    document.querySelectorAll('.credit-wallet[data-credit-tip-ar]').forEach(function (node) {
      var tip = language === 'ar' ? node.getAttribute('data-credit-tip-ar') : node.getAttribute('data-credit-tip-en');
      if (tip) {
        node.setAttribute('title', tip);
        var chip = node.querySelector('.credit-chip');
        if (chip) chip.setAttribute('title', tip);
      }
    });
    applyVoiceFilters();
    root.lang = language;
    root.dir = language === 'ar' ? 'rtl' : 'ltr';
    document.cookie = 'rateb_ui_lang=' + language + ';path=/;SameSite=Lax';
    if (langButton) langButton.textContent = language === 'ar' ? 'EN' : 'AR';
    localStorage.setItem('rateb-lang', language);
    document.querySelectorAll('input[name="lang"]').forEach(function (node) {
      node.value = language;
    });
  }

  if (langButton) {
    langButton.onclick = function () {
      language = language === 'en' ? 'ar' : 'en';
      apply();
    };
  }
  apply();
  initTabs();
  var playing = document.querySelector('audio.card-voice');
  if (playing && new URLSearchParams(location.search).get('play') === '1') {
    var started = playing.play();
    if (started && started.catch) started.catch(function () {});
  }

  function initTabs() {
    var tabs = document.querySelectorAll('[data-tab]');
    if (!tabs.length) return;
    var flowNames = ['content', 'produce', 'ready'];
    var legacyMap = {
      idea: 'content',
      strategy: 'content',
      copy: 'content',
      ai: 'content',
      overview: 'content',
      details: 'content',
      planner: 'content',
      variations: 'content',
      brand: 'content',
      media: 'produce',
      images: 'produce',
      voice: 'produce',
      video: 'produce',
      produce: 'produce',
      ready: 'ready'
    };
    function resolveFlow(name) {
      if (!name) return 'content';
      if (flowNames.indexOf(name) >= 0) return name;
      return legacyMap[name] || 'content';
    }
    function openTab(name) {
      var flow = resolveFlow(name);
      document.body.classList.add('tabs-ready');
      document.querySelectorAll('[data-panel]').forEach(function (panel) {
        var panelFlow = panel.getAttribute('data-flow') || panel.getAttribute('data-panel');
        var panelName = panel.getAttribute('data-panel');
        var on = panelFlow === flow || panelName === flow;
        panel.classList.toggle('is-active', on);
      });
      tabs.forEach(function (tab) {
        var on = resolveFlow(tab.getAttribute('data-tab')) === flow;
        tab.classList.toggle('is-active', on);
        tab.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      var activeTab = document.querySelector('[data-tab].is-active');
      if (activeTab) {
        try { activeTab.scrollIntoView({ inline: 'center', block: 'nearest', behavior: 'smooth' }); } catch (e) {}
      }
    }
    tabs.forEach(function (tab) {
      tab.onclick = function () {
        var name = tab.getAttribute('data-tab');
        openTab(name);
        history.replaceState(null, '', '#' + resolveFlow(name));
      };
    });
    document.querySelectorAll('[data-open]').forEach(function (node) {
      node.onclick = function () {
        var name = node.getAttribute('data-open');
        openTab(name);
        history.replaceState(null, '', '#' + resolveFlow(name));
      };
    });
    var hash = (location.hash || '').replace('#', '');
    var box = document.querySelector('[data-campaign-points-total]');
    var fallback = box ? (box.getAttribute('data-default-flow') || 'content') : 'content';
    openTab(hash || fallback);
  }

  document.querySelectorAll('form[data-ai]').forEach(function (form) {
    form.onsubmit = async function (event) {
      event.preventDefault();
      if (form.getAttribute('data-locked') === '1' && !window.confirm(dict[language].regen_confirm)) {
        return;
      }
      if (form.getAttribute('data-locked') === '1') {
        var confirmInput = form.querySelector('input[name="confirm"]');
        if (confirmInput) confirmInput.value = '1';
      }
      var status = document.getElementById(form.getAttribute('data-status') || '');
      var button = form.querySelector('button[type="submit"]');
      var busyKey = form.getAttribute('data-busy') || 'generating';
      if (button) {
        button.disabled = true;
        button.classList.add('is-busy');
      }
      if (status) {
        status.className = 'notice stage-status';
        status.textContent = dict[language][busyKey] || dict[language].generating;
      }
      var controller = new AbortController();
      var timer = setTimeout(function () { controller.abort(); }, 100000);
      var watchToken = String(Date.now());
      var body = new FormData(form);
      body.append('watch', watchToken);
      var idInput = form.querySelector('[name="campaign_id"]');
      var stageInput = form.querySelector('[name="stage"]');
      var watchId = idInput ? idInput.value : '';
      var watchStage = stageInput ? stageInput.value : '';
      var finished = false;
      var poll = setInterval(function () {
        if (finished || !watchStage) return;
        fetch('/app/ai/generate.php?campaign_id=' + encodeURIComponent(watchId) + '&stage=' + encodeURIComponent(watchStage) + '&watch=' + encodeURIComponent(watchToken))
          .then(function (watch) { return watch.json(); })
          .then(function (watched) {
            if (finished) return;
            if (watched.ready) {
              finished = true;
              clearInterval(poll);
              location.reload();
            } else if (watched.failed) {
              finished = true;
              clearInterval(poll);
              controller.abort();
            }
          })
          .catch(function () {});
      }, 2000);
      try {
        var response = await fetch('/app/ai/generate.php', { method: 'POST', body: body, signal: controller.signal });
        clearTimeout(timer);
        clearInterval(poll);
        if (finished) return;
        finished = true;
        var payload = await response.json();
        if (!response.ok) {
          var failed = new Error(payload.error || dict[language].ai_failed || 'Request failed');
          failed.code = payload.code || '';
          throw failed;
        }
        var target = new URL(payload.redirect || location.href, location.href);
        if (target.pathname === location.pathname && target.search === location.search) {
          if (target.hash) history.replaceState(null, '', target.hash);
          location.reload();
        } else {
          location.href = target.href;
        }
      } catch (error) {
        clearTimeout(timer);
        clearInterval(poll);
        if (finished && error.name === 'AbortError') {
          if (status) {
            status.className = 'notice is-error stage-status';
            status.textContent = dict[language].ai_failed || error.message;
          }
          if (button) {
            button.disabled = false;
            button.classList.remove('is-busy');
          }
          return;
        }
        finished = true;
        if (status) {
          status.className = 'notice is-error stage-status';
          var failText = error.name === 'AbortError' ? dict[language].write_slow : error.message;
          status.textContent = '';
          if (error.code === 'credits' || error.code === 'package') {
            var creditLink = document.createElement('a');
            creditLink.href = '/?pricing=1#pricing';
            creditLink.textContent = failText;
            status.appendChild(creditLink);
          } else {
            status.textContent = failText;
          }
        }
        if (button) {
          button.disabled = false;
          button.classList.remove('is-busy');
        }
      }
    };
  });

  document.querySelectorAll('[data-copy]').forEach(function (button) {
    button.onclick = async function () {
      var node = document.getElementById(button.getAttribute('data-copy'));
      if (!node) return;
      try {
        await navigator.clipboard.writeText(node.innerText);
        button.textContent = dict[language].copied;
      } catch (error) {
        button.textContent = dict[language].copy_failed;
      }
    };
  });

  var form = document.getElementById('generateForm');
  if (form) {
    form.onsubmit = async function (event) {
      event.preventDefault();
      var status = document.getElementById('status');
      var button = document.getElementById('generate');
      var langInput = document.getElementById('gen-lang');
      if (langInput) langInput.value = language;
      button.disabled = true;
      button.classList.add('is-busy');
      status.className = 'notice';
      status.textContent = dict[language].generating;
      try {
        var response = await fetch('/app/ai/generate.php', { method: 'POST', body: new FormData(form) });
        var payload = await response.json();
        if (!response.ok) throw new Error(payload.error || 'Generation failed');
        location.href = payload.redirect;
      } catch (error) {
        status.className = 'notice is-error';
        status.textContent = error.message;
        button.disabled = false;
        button.classList.remove('is-busy');
      }
    };
  }

  function linkUpgrade(node) {
    if (!node) return;
    var text = node.textContent || '';
    if (text.indexOf('ترقية الباقة') === -1 && !/upgrade/i.test(text)) return;
    node.textContent = '';
    var link = document.createElement('a');
    link.href = '/?pricing=1#pricing';
    link.textContent = text;
    node.appendChild(link);
  }

  var imageForm = document.getElementById('imageForm');
  if (imageForm) {
    imageForm.onsubmit = async function (event) {
      event.preventDefault();
      if (imageForm.getAttribute('data-running') === '1') return;
      imageForm.setAttribute('data-running', '1');
      var status = document.getElementById(imageForm.getAttribute('data-status') || 'image-status');
      var loader = document.getElementById('image-loader');
      var button = imageForm.querySelector('button');
      if (button) {
        button.disabled = true;
        button.classList.add('is-busy');
      }
      var providerSelect = imageForm.querySelector('[name="image_provider"]');
      var imageProvider = ((providerSelect && providerSelect.value) || 'auto').toLowerCase();
      var isNanoBanana = imageProvider === 'nanobanana21' || imageProvider === 'gemini_nano' || imageProvider === 'gemini-nano-banana-2.1';
      if (loader) {
        loader.hidden = false;
        loader.innerHTML = '<span class="loader" aria-hidden="true"></span>' + (isNanoBanana
          ? (language === 'ar' ? 'جاري التوليد عبر نانو بانانا 2.1' : 'Generating with Nano Banana 2.1')
          : (language === 'ar' ? 'جاري تجهيز الصورة' : 'Preparing the image'));
      }
      if (status) {
        status.className = 'notice stage-status';
        status.textContent = '';
      }
      var ttl = Number(imageForm.getAttribute('data-job-ttl') || 60);
      if (isNanoBanana) ttl = Math.max(ttl, 100);
      var deadline = Date.now() + (ttl * 1000);
      var jobId = '';
      try {
        var imagesTab = document.querySelector('[data-tab="images"]');
        if (imagesTab) imagesTab.click();
        var payload = { pending: true };
        while (payload.pending) {
          if (Date.now() > deadline + 20000) {
            var timedOut = new Error(dict[language].image_timeout);
            timedOut.code = 'image_timeout';
            throw timedOut;
          }
          payload = await requestImage(imageForm, jobId);
          if (payload.job_id) jobId = payload.job_id;
          if (payload.expires_at) deadline = Number(payload.expires_at) * 1000;
          if (loader && payload.pending) {
            var waitSec = Number(payload.wait || 0);
            var queuePos = Number(payload.queue_position || 0);
            // Do not abort while queued — overall deadline is payload.expires_at (job TTL).
            var waitLabel = language === 'ar' ? 'جاري تجهيز الصورة' : 'Preparing the image';
            if (waitSec >= 30 || queuePos >= 5) {
              var mins = Math.max(1, Math.ceil(waitSec / 60));
              waitLabel = language === 'ar'
                ? ('في قائمة الانتظار… تقريباً ' + mins + ' دقائق' + (queuePos > 0 ? (' (ترتيب ' + queuePos + ')') : ''))
                : ('Queued… about ' + mins + ' min' + (queuePos > 0 ? (' (#' + queuePos + ')') : ''));
            }
            loader.innerHTML = '<span class="loader" aria-hidden="true"></span>' + waitLabel;
          }
          if (!payload.pending) break;
          await new Promise(function (resolve) { setTimeout(resolve, 3000); });
        }
        if (!payload.ok) throw new Error(payload.error || dict[language].image_failed);
        if (loader) loader.hidden = true;
        if (status) {
          status.className = 'notice stage-status';
          status.textContent = '';
        }
        showGeneratedImage(imageForm, payload.media_id, payload.provider || imageProvider, payload.model || '');
        imageForm.removeAttribute('data-running');
        if (button) {
          button.disabled = false;
          button.classList.remove('is-busy');
        }
      } catch (error) {
        imageForm.removeAttribute('data-running');
        if (loader) loader.hidden = true;
        if (status) {
          status.className = 'notice is-error stage-status';
          status.textContent = error.code === 'image_timeout'
            ? (dict[language].image_timeout)
            : (error.code === 'image_providers_unavailable'
              ? (error.message || dict[language].image_providers_unavailable)
              : (error.code === 'image_queued'
                ? (error.message || dict[language].image_queued)
                : (error.message || dict[language].image_failed)));
          linkUpgrade(status);
        }
        if (button) {
          button.disabled = false;
          button.classList.remove('is-busy');
        }
      }
    };
  }

  function showGeneratedImage(form, mediaId, provider, model) {
    var panel = document.getElementById('images');
    if (!panel || !mediaId) {
      location.reload();
      return;
    }
    var empty = panel.querySelector('.empty');
    if (empty) empty.remove();
    var grid = panel.querySelector('.generated-images');
    if (!grid) {
      grid = document.createElement('div');
      grid.className = 'media-grid generated-images';
      panel.appendChild(grid);
    }
    var csrf = (form.querySelector('[name="csrf"]') || {}).value || '';
    var arabic = document.documentElement.lang === 'ar' || language === 'ar';
    var card = document.createElement('article');
    card.className = 'media-card';
    var badges = '';
    if (provider === 'nanobanana21' || provider === 'gemini_nano') {
      badges = '<p class="badge">Nano Banana 2.1</p>';
      if (model) badges += '<p class="badge">' + String(model).replace(/[<>&"]/g, '') + '</p>';
    }
    card.innerHTML = '<button type="button" class="image-preview" data-kind="image"><img alt=""></button>'
      + badges
      + '<form method="post" action="/app/media/delete.php"><input type="hidden" name="csrf"><input type="hidden" name="id"><input type="hidden" name="panel" value="images"><button type="submit" class="quiet"></button></form>'
      + '<form method="post" action="/app/media/approve.php"><input type="hidden" name="csrf"><input type="hidden" name="id"><button type="submit" class="primary"></button></form>';
    var src = '/app/media/file.php?id=' + mediaId;
    card.querySelector('img').src = src;
    card.querySelector('.image-preview').setAttribute('data-src', src);
    card.querySelectorAll('[name="csrf"]').forEach(function (input) { input.value = csrf; });
    card.querySelectorAll('[name="id"]').forEach(function (input) { input.value = String(mediaId); });
    card.querySelector('.quiet').textContent = arabic ? 'حذف' : 'Delete';
    card.querySelector('.primary').textContent = arabic ? 'اعتماد الصورة' : 'Approve image';
    grid.prepend(card);
  }

  function drawAdPoster(form) {
    var headline = ((form.querySelector('[name="headline"]') || {}).value || '').trim();
    var product = 'RATEB AI';
    var ratio = ((form.querySelector('[name="ratio"]') || {}).value || '1:1');
    var width = 768;
    var height = 768;
    if (ratio === '4:5') { width = 640; height = 800; }
    if (ratio === '9:16') { width = 720; height = 1280; }
    var canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    var ctx = canvas.getContext('2d');
    var paint = ctx.createLinearGradient(0, 0, width, height);
    paint.addColorStop(0, '#1b1038');
    paint.addColorStop(1, '#5a3ec8');
    ctx.fillStyle = paint;
    ctx.fillRect(0, 0, width, height);
    ctx.fillStyle = '#d6c7ff';
    ctx.textAlign = 'center';
    ctx.direction = 'rtl';
    ctx.font = '700 ' + Math.round(width * 0.045) + 'px Tahoma, Arial, sans-serif';
    ctx.fillText(product, width / 2, Math.round(height * 0.14));
    var fontSize = Math.round(width * 0.062);
    var words = headline.split(/\s+/).filter(Boolean);
    var lines = [];
    function measure(size) {
      ctx.font = '700 ' + size + 'px Tahoma, Arial, sans-serif';
      lines = [];
      var line = '';
      words.forEach(function (word) {
        var next = line === '' ? word : line + ' ' + word;
        if (ctx.measureText(next).width > width * 0.84 && line !== '') {
          lines.push(line);
          line = word;
        } else {
          line = next;
        }
      });
      if (line !== '') lines.push(line);
    }
    measure(fontSize);
    while (lines.length > 7 && fontSize > 28) {
      fontSize -= 4;
      measure(fontSize);
    }
    var gap = Math.round(fontSize * 1.4);
    var block = lines.length * gap;
    var top = Math.max(Math.round(height * 0.28), Math.round((height - block) / 2));
    ctx.fillStyle = '#ffffff';
    lines.forEach(function (row, index) {
      ctx.fillText(row, width / 2, top + index * gap);
    });
    return new Promise(function (resolve) {
      canvas.toBlob(function (blob) { resolve(blob); }, 'image/png');
    });
  }

  async function requestImage(form, jobId) {
    var body = new FormData(form);
    if (jobId) body.set('job_id', jobId);
    var provider = ((form.querySelector('[name="image_provider"]') || {}).value || 'auto').toLowerCase();
    var isNanoBanana = provider === 'nanobanana21' || provider === 'gemini_nano' || provider === 'gemini-nano-banana-2.1';
    if (!jobId && !isNanoBanana) {
      var poster = await drawAdPoster(form);
      if (poster) body.set('poster', poster, 'ad-poster.png');
    }
    var controller = new AbortController();
    var timer = setTimeout(function () { controller.abort(); }, isNanoBanana ? 100000 : 30000);
    try {
      var response = await fetch('/app/ai/image.php', { method: 'POST', body: body, signal: controller.signal });
      clearTimeout(timer);
      var payload = {};
      try {
        payload = await response.json();
      } catch (parseError) {
        payload = {};
      }
      if (!response.ok) {
        var failed = new Error(payload.error || (payload.code === 'image_timeout' ? dict[language].image_timeout : dict[language].image_failed));
        failed.code = payload.code || '';
        throw failed;
      }
      return payload;
    } catch (error) {
      clearTimeout(timer);
      if (error.name === 'AbortError' && jobId) {
        return { pending: true, state: 'pending', job_id: jobId };
      }
      if (error.name === 'AbortError') {
        var waiting = new Error(dict[language].image_queued);
        waiting.code = 'image_queued';
        throw waiting;
      }
      throw error;
    }
  }

  var voiceForm = document.getElementById('voiceForm');
  if (voiceForm) {
    voiceForm.onsubmit = async function (event) {
      event.preventDefault();
      var voiceTab = document.querySelector('[data-tab="produce"], [data-tab="voice"]');
      if (voiceTab) voiceTab.click();
      var status = document.getElementById(voiceForm.getAttribute('data-status') || 'voice-status');
      var button = voiceForm.querySelector('button');
      var pickedGender = voiceForm.querySelector('input[name="gender"]:checked');
      if (!pickedGender) {
        if (button) {
          button.disabled = false;
          button.classList.remove('is-busy');
        }
        if (status) {
          status.className = 'notice is-error stage-status';
          status.textContent = language === 'ar' ? 'اختر الجنس: ذكر أو أنثى.' : 'Choose a gender: Male or Female.';
        }
        return;
      }
      var picked = voiceForm.querySelector('input[name="voice"]:checked') || voiceForm.querySelector('input[name="voice"]');
      if (picked) picked.checked = true;
      if (!voiceForm.querySelector('input[name="voice"]:checked')) {
        if (button) {
          button.disabled = false;
          button.classList.remove('is-busy');
        }
        var voiceStatus = document.getElementById(voiceForm.getAttribute('data-status') || 'voice-status');
        if (voiceStatus) {
          voiceStatus.className = 'notice is-error stage-status';
          voiceStatus.textContent = language === 'ar' ? 'اختر الجنس ثم الدولة واللهجة، ويظهر الصوت المعتمد تلقائياً.' : 'Choose gender, then country and dialect. The approved voice is selected for you.';
        }
        return;
      }
      var pickedVoiceGender = (picked.getAttribute('data-voice-gender-value') || '').toLowerCase();
      if (pickedVoiceGender && pickedVoiceGender !== String(pickedGender.value || '').toLowerCase()) {
        if (button) {
          button.disabled = false;
          button.classList.remove('is-busy');
        }
        if (status) {
          status.className = 'notice is-error stage-status';
          status.textContent = language === 'ar'
            ? 'الصوت المختار لا يطابق الجنس. لن نبدّل إلى الجنس الآخر تلقائياً.'
            : 'Selected voice does not match gender. The opposite gender will not be substituted.';
        }
        return;
      }
      document.querySelectorAll('input[name="lang"]').forEach(function (node) {
        node.value = language;
      });
      if (button) {
        button.disabled = true;
        button.classList.add('is-busy');
      }
      if (status) {
        status.className = 'notice stage-status';
        status.textContent = dict[language].generating_voice;
      }
      var campaignId = (voiceForm.querySelector('[name="campaign_id"]') || {}).value || '';
      var current = '';
      var existing = document.querySelector('audio.card-voice');
      if (existing) current = existing.getAttribute('src') || '';
      var stopped = false;
      var showVoice = function (src) {
        if (stopped || !src || src === current) return;
        stopped = true;
        clearInterval(watch);
        location.href = '/campaign.php?id=' + encodeURIComponent(campaignId) + '&play=1#produce';
      };
      var watch = setInterval(async function () {
        if (stopped || !campaignId) return;
        try {
          var look = await fetch('/campaign.php?id=' + encodeURIComponent(campaignId), { credentials: 'same-origin', cache: 'no-store' });
          var html = await look.text();
          var match = html.match(/class="card-voice"[^>]*src="([^"]+)"/);
          if (match) showVoice(match[1]);
        } catch (ignore) {}
      }, 2000);
      try {
        var response = await fetch('/app/ai/voice.php', { method: 'POST', body: new FormData(voiceForm) });
        var payload = {};
        try {
          payload = await response.json();
        } catch (parseError) {
          throw new Error(dict[language].voice_provider || 'Voice generation failed');
        }
        if (!response.ok || !payload.ok) throw new Error(payload.error || dict[language].voice_provider || 'Voice generation failed');
        stopped = true;
        clearInterval(watch);
        if (status) {
          status.className = 'notice stage-status';
          status.textContent = dict[language].voice_saved;
        }
        if (payload.redirect) location.href = payload.redirect;
      } catch (error) {
        stopped = true;
        clearInterval(watch);
        if (status) {
          status.className = 'notice is-error stage-status';
          status.textContent = error.message || dict[language].voice_provider;
          linkUpgrade(status);
        }
        if (button) {
          button.disabled = false;
          button.classList.remove('is-busy');
        }
      }
    };
  }
  document.querySelectorAll('[data-voice-library]').forEach(function (library) {
      library.addEventListener('click', function (event) {
        var label = event.target.closest('label,button');
        var input = label ? label.querySelector('[data-voice-id]') : null;
        var player = library.querySelector('[data-voice-player]');
        if (!input || !player) return;
        var note = library.querySelector('[data-voice-note]');
        var voice = (library._voices || []).find(function (item) { return item.id === (input.getAttribute('data-voice-id') || input.value); });
        if (!voice || !voice.preview_url) {
          player.hidden = true;
          player.removeAttribute('src');
          if (note) note.textContent = language === 'ar' ? 'لا توجد عينة منشورة لهذا الصوت.' : 'This voice has no published sample.';
          return;
        }
        fetch('/app/ai/voice-preview.php?voice=' + encodeURIComponent(voice.id)).then(function (response) {
          if (!response.ok || !String(response.headers.get('content-type') || '').includes('audio')) {
            player.hidden = true;
            if (note) note.textContent = language === 'ar' ? 'لا توجد عينة منشورة لهذا الصوت.' : 'This voice has no published sample.';
            return null;
          }
          return response.blob();
        }).then(function (blob) {
          if (!blob) return;
          if (note) note.textContent = '';
          if (player._sample) URL.revokeObjectURL(player._sample);
          player._sample = URL.createObjectURL(blob);
          player.hidden = false;
          player.src = player._sample;
          player.play().catch(function () {});
        }).catch(function () {
          player.hidden = true;
          if (note) note.textContent = language === 'ar' ? 'تعذر تشغيل العينة.' : 'The sample could not be played.';
        });
      });
    });
    var libraries = document.querySelectorAll('[data-voice-library]');
    if (libraries.length) {
      fetch('/app/ai/voices.php', { credentials: 'same-origin' }).then(function (response) {
        return response.text().then(function (raw) {
          var payload = null;
          try { payload = raw ? JSON.parse(raw) : null; } catch (err) { payload = null; }
          return { okHttp: response.ok, payload: payload };
        });
      }).then(function (result) {
        var payload = result && result.payload;
        libraries.forEach(function (library) {
          var note = library.querySelector('[data-voice-note]');
          var picks = library.querySelector('[data-voice-picks]');
          var countrySelect = library.querySelector('[data-voice-country]');
          var dialectSelect = library.querySelector('[data-voice-dialect]');
          var searchInput = library.querySelector('[data-voice-search]');
          var genderInputs = library.querySelectorAll('[data-voice-gender]');
          applyVoiceFilters();
          if (!payload || !payload.ok) {
            if (note) {
              note.textContent = language === 'ar' ? 'تعذر تحميل كتالوج الأصوات.' : 'The voice catalog could not be loaded.';
            }
            return;
          }
          var voices = payload.voices || [];
          library._voices = voices;
          library._approvedVoices = payload.approved_voices || {};
          var campaignId = String(library.getAttribute('data-campaign-id') || (library.querySelector('[name="campaign_id"]') || {}).value || '');
          var prefKey = campaignId ? ('rateb-voice-pref:' + campaignId) : '';
          var normalizeGender = function (value) {
            var g = String(value || '').toLowerCase();
            if (g === 'm' || g === 'male') return 'male';
            if (g === 'f' || g === 'female') return 'female';
            return '';
          };
          var approvedIdForGender = function (gender) {
            var row = (library._approvedVoices || {})[gender];
            return row && row.id ? String(row.id) : (gender === 'female' ? 'hamsa_ksa_hiba' : 'hamsa_ksa_fahd');
          };
          var readStoredPref = function () {
            var gender = normalizeGender(library.getAttribute('data-saved-gender') || '');
            var voiceId = String(library.getAttribute('data-saved-voice') || '').trim();
            if (prefKey) {
              try {
                var raw = localStorage.getItem(prefKey);
                if (raw) {
                  var parsed = JSON.parse(raw);
                  if (parsed && typeof parsed === 'object') {
                    var localGender = normalizeGender(parsed.gender || '');
                    var localVoice = String(parsed.voice_id || parsed.voiceId || '').trim();
                    if (localGender) gender = localGender;
                    if (localVoice) voiceId = localVoice;
                  }
                }
              } catch (err) {}
            }
            if (!gender && voiceId) {
              if (/nouf|hiba/i.test(voiceId)) gender = 'female';
              else if (/seraj|fahd/i.test(voiceId)) gender = 'male';
            }
            if (gender === 'female' && (!voiceId || /seraj|fahd/i.test(voiceId))) voiceId = approvedIdForGender('female');
            if (gender === 'male' && (!voiceId || /nouf|hiba/i.test(voiceId))) voiceId = approvedIdForGender('male');
            return { gender: gender, voice_id: voiceId };
          };
          var applyGenderRadios = function (gender) {
            var g = normalizeGender(gender);
            if (!g) return;
            genderInputs.forEach(function (input) {
              input.checked = normalizeGender(input.value) === g;
            });
          };
          var persistVoicePref = function (gender, voiceId) {
            var g = normalizeGender(gender) || selectedGender();
            var id = String(voiceId || '').trim();
            if (!id) id = approvedIdForGender(g);
            if (g === 'female' && /seraj|fahd/i.test(id)) id = approvedIdForGender('female');
            if (g === 'male' && /nouf|hiba/i.test(id)) id = approvedIdForGender('male');
            library.setAttribute('data-saved-gender', g);
            library.setAttribute('data-saved-voice', id);
            if (prefKey) {
              try {
                localStorage.setItem(prefKey, JSON.stringify({ gender: g, voice_id: id }));
              } catch (err) {}
            }
            if (!campaignId) return;
            var csrf = library.getAttribute('data-csrf') || ((library.querySelector('[name="csrf"]') || {}).value || '');
            if (!csrf) return;
            var body = new FormData();
            body.append('csrf', csrf);
            body.append('campaign_id', campaignId);
            body.append('gender', g);
            body.append('voice_id', id);
            fetch('/app/campaign/voice-pref.php', { method: 'POST', body: body, credentials: 'same-origin' }).catch(function () {});
          };
          var selectedGender = function () {
            var checked = library.querySelector('[data-voice-gender]:checked');
            var fromRadio = normalizeGender(checked ? checked.value : '');
            if (fromRadio) return fromRadio;
            var stored = readStoredPref();
            if (stored.gender) return stored.gender;
            return 'male';
          };
          var preferredVoiceForGender = function (gender) {
            var g = normalizeGender(gender) || 'male';
            var approved = approvedIdForGender(g);
            var stored = readStoredPref();
            if (stored.gender === g && stored.voice_id) {
              var match = voices.find(function (voice) {
                return voice.id === stored.voice_id && normalizeGender(voice.gender) === g;
              });
              if (match) return stored.voice_id;
              if (stored.voice_id === approved) return approved;
            }
            return approved;
          };
          var defaultVoiceId = preferredVoiceForGender(selectedGender());
          var initialPref = readStoredPref();
          if (initialPref.gender) {
            applyGenderRadios(initialPref.gender);
            defaultVoiceId = preferredVoiceForGender(initialPref.gender);
          }
          var countryNames = { SD: 'السودان', JO: 'الأردن', PS: 'فلسطين', TN: 'تونس', IQ: 'العراق', OM: 'عُمان', SA: 'السعودية', EG: 'مصر', YE: 'اليمن', SY: 'سوريا', KW: 'الكويت', BH: 'البحرين', QA: 'قطر', AE: 'الإمارات', LB: 'لبنان', LY: 'ليبيا', MA: 'المغرب', DZ: 'الجزائر', MSA: 'العربية الفصحى' };
          var dialectNames = { Darfur: 'دارفور', Mafraq: 'المفرق', Tunisian: 'تونسية', Tunis: 'تونس', Hebron: 'الخليل', Mosul: 'الموصل', Muscat: 'مسقط', Yemeni: 'يمنية', Gaza: 'غزة', Najdi: 'نجدية', Cairo: 'القاهرة', Maan: 'معان', Hijazi: 'حجازية', Kuwaiti: 'كويتية', 'Modern Standard Arabic': 'فصحى', Saudi: 'سعودية', Tihami: 'تهامية', Idlib: 'إدلب', Bahraini: 'بحرينية', Karak: 'الكرك', Irbid: 'إربد', Galilee: 'الجليل', Sudanese: 'سودانية', Qatari: 'قطرية', Emirati: 'إماراتية', Khartoum: 'الخرطوم', Syrian: 'سورية', Sanaa: 'صنعاء', 'Central Sudan': 'وسط السودان', Taiz: 'تعز', Aleppo: 'حلب', 'Port Said': 'بورسعيد', Amman: 'عمّان', Palestinian: 'فلسطينية', 'Northern Syria': 'شمال سوريا', Jordanian: 'أردنية', 'Southern Tunisia': 'جنوب تونس', 'Southern Lebanon': 'جنوب لبنان', Nablus: 'نابلس', Quneitra: 'القنيطرة', Moroccan: 'مغربية', Iraqi: 'عراقية', Zarqa: 'الزرقاء', 'Northern Jordan': 'شمال الأردن', Omani: 'عُمانية', 'Eastern Saudi Arabia': 'الشرقية', 'Northern Yemen': 'شمال اليمن', Suwayda: 'السويداء', Homs: 'حمص', Hauran: 'حوران', Tripoli: 'طرابلس', Jazira: 'الجزيرة', Balqa: 'البلقاء', Aden: 'عدن', Asiri: 'عسيرية', Baghdad: 'بغداد', Ajloun: 'عجلون', 'Inland Oman': 'داخلية عُمان', Libyan: 'ليبية', Beheira: 'البحيرة', Qassim: 'القصيم', Misrata: 'مصراتة', Fayoum: 'الفيوم', Beirut: 'بيروت', Egyptian: 'مصرية', Najran: 'نجران', Hail: 'حائل', Ghor: 'الغور', 'Abu Dhabi': 'أبوظبي', Sharjah: 'الشارقة', 'Southern Saudi Arabia': 'جنوب السعودية', Jawf: 'الجوف', 'Al Ain': 'العين', Yafai: 'يافع', Barqa: 'برقة', Socotra: 'سقطرى', 'Northern Palestine': 'شمال فلسطين', 'West Bank': 'الضفة', Casablanca: 'الدار البيضاء', Kairouan: 'القيروان', Sfax: 'صفاقس', 'Coastal Tunisia': 'الساحل التونسي', Oran: 'وهران', 'Saharan Algeria': 'صحراء الجزائر', Algerian: 'جزائرية', Algiers: 'الجزائر العاصمة', 'Inland Tunisia': 'داخلية تونس', 'Northern Morocco': 'شمال المغرب', 'Southern Palestine': 'جنوب فلسطين', Rabat: 'الرباط', Dubai: 'دبي', 'Central Palestine': 'وسط فلسطين', Alexandria: 'الإسكندرية', Manama: 'المنامة' };
          var codeCountry = { sa: 'SA', saudi: 'SA', eg: 'EG', ae: 'AE', lb: 'LB', bh: 'BH', jo: 'JO', pal: 'PS', ps: 'PS', iq: 'IQ', sy: 'SY', tn: 'TN', ye: 'YE', dz: 'DZ', kw: 'KW', ly: 'LY', ma: 'MA', om: 'OM', sd: 'SD', qa: 'QA', msa: 'MSA' };
          var codeNames = { msa: 'فصحى', sa: 'سعودية', 'saudi-najdi': 'نجدية', 'saudi-hijazi': 'حجازية', 'sa-asiri': 'عسيرية', 'sa-eastern': 'الشرقية', 'sa-najran': 'نجران', 'sa-hail': 'حائل', 'sa-jawf': 'الجوف', 'sa-north': 'شمال السعودية', 'sa-qassim': 'القصيم', 'sa-south': 'جنوب السعودية', eg: 'مصرية', 'eg-cairene': 'القاهرة', 'eg-alexandrian': 'الإسكندرية', 'eg-beheira': 'البحيرة', 'eg-saidi': 'صعيدية', 'eg-fayoum': 'الفيوم', 'eg-portsaid': 'بورسعيد', ae: 'إماراتية', 'ae-sharjah': 'الشارقة', 'ae-dubai': 'دبي', 'ae-abudhabi': 'أبوظبي', 'ae-alain': 'العين', lb: 'لبنانية', 'lb-beiruti': 'بيروت', 'lb-south': 'جنوب لبنان', 'lb-tripoli': 'طرابلس', bh: 'بحرينية', 'bh-manama': 'المنامة', jo: 'أردنية', 'jo-ammani': 'عمّان', 'jo-zarqa': 'الزرقاء', 'jo-balqa': 'البلقاء', 'jo-karak': 'الكرك', 'jo-maan': 'معان', 'jo-mafraq': 'المفرق', 'jo-north': 'شمال الأردن', 'jo-irbid': 'إربد', 'jo-south': 'جنوب الأردن', 'jo-ajloun': 'عجلون', 'jo-ghor': 'الغور', pal: 'فلسطينية', 'ps-gaza': 'غزة', 'ps-hebron': 'الخليل', 'ps-central': 'وسط فلسطين', 'ps-nablus': 'نابلس', 'ps-westbank': 'الضفة', 'ps-galilee': 'الجليل', 'ps-north': 'شمال فلسطين', 'ps-south': 'جنوب فلسطين', iq: 'عراقية', 'iq-baghdadi': 'بغداد', 'iq-mosul': 'الموصل', 'iq-najaf': 'النجف', 'iq-south': 'جنوب العراق', sy: 'سورية', 'sy-damascene': 'دمشق', 'sy-homs': 'حمص', 'sy-north': 'شمال سوريا', 'sy-aleppo': 'حلب', 'sy-idlib': 'إدلب', 'sy-jazira': 'الجزيرة', 'sy-suwayda': 'السويداء', 'sy-hauran': 'حوران', 'sy-quneitra': 'القنيطرة', tn: 'تونسية', 'tn-capital': 'تونس', 'tn-south': 'جنوب تونس', 'tn-coastal': 'الساحل التونسي', 'tn-inland': 'داخلية تونس', 'tn-kairouan': 'القيروان', 'tn-sfax': 'صفاقس', ye: 'يمنية', 'ye-adani': 'عدن', 'ye-taiz': 'تعز', 'ye-north': 'شمال اليمن', 'ye-sanaani': 'صنعاء', 'ye-socotra': 'سقطرى', 'ye-south': 'جنوب اليمن', 'ye-tihami': 'تهامية', 'ye-yafai': 'يافع', dz: 'جزائرية', 'dz-oran': 'وهران', 'dz-capital': 'الجزائر العاصمة', 'dz-sahara': 'صحراء الجزائر', kw: 'كويتية', ly: 'ليبية', 'ly-barqa': 'برقة', 'ly-tripoli': 'طرابلس', 'ly-misrata': 'مصراتة', ma: 'مغربية', 'ma-rabat': 'الرباط', 'ma-casablanca': 'الدار البيضاء', 'ma-north': 'شمال المغرب', om: 'عُمانية', 'om-batinah': 'الباطنة', 'om-inland': 'داخلية عُمان', 'om-muscat': 'مسقط', sd: 'سودانية', 'sd-khartoum': 'الخرطوم', 'sd-central': 'وسط السودان', 'sd-darfur': 'دارفور', qa: 'قطرية' };
          var splitPlace = function (voice) {
            var raw = String(voice.dialect || '').trim();
            if (codeNames[raw]) {
              var prefix = raw === 'msa' ? 'msa' : raw.split('-')[0];
              return { country: codeCountry[prefix] || '', dialect: raw };
            }
            var chars = Array.from(raw);
            var country = '';
            if (chars.length >= 2 && chars[0] >= '\u{1F1E6}' && chars[0] <= '\u{1F1FF}' && chars[1] >= '\u{1F1E6}' && chars[1] <= '\u{1F1FF}') {
              country = String.fromCharCode(chars[0].codePointAt(0) - 0x1F1E6 + 65, chars[1].codePointAt(0) - 0x1F1E6 + 65);
            } else if (raw.indexOf('🌐') !== -1) {
              country = 'MSA';
            }
            var dialect = raw.replace(/[\u{1F1E6}-\u{1F1FF}\u{1F310}]/gu, '').replace(/\s+/g, ' ').trim();
            return { country: country, dialect: dialect };
          };
          var dialectLabel = function (name) { return language === 'ar' ? (codeNames[name] || dialectNames[name] || name) : name; };
          var countryLabel = function (code) { return language === 'ar' ? (countryNames[code] || code) : code; };
          var countries = {};
          voices.forEach(function (voice) {
            var place = splitPlace(voice);
            voice._country = place.country;
            voice._dialect = place.dialect;
            if (place.country) countries[place.country] = true;
          });
          Object.keys(countries).sort(function (a, b) { return countryLabel(a).localeCompare(countryLabel(b), language === 'ar' ? 'ar' : 'en'); }).forEach(function (code) {
            var option = document.createElement('option');
            option.value = code;
            option.textContent = countryLabel(code);
            countrySelect.appendChild(option);
          });
          var fillDialects = function () {
            var first = dialectSelect.options[0];
            dialectSelect.textContent = '';
            dialectSelect.appendChild(first);
            var found = {};
            voices.forEach(function (voice) {
              if (voice._country === countrySelect.value && voice._dialect) found[voice._dialect] = true;
            });
            Object.keys(found).sort(function (a, b) { return dialectLabel(a).localeCompare(dialectLabel(b), language === 'ar' ? 'ar' : 'en'); }).forEach(function (name) {
              var option = document.createElement('option');
              option.value = name;
              option.textContent = dialectLabel(name);
              dialectSelect.appendChild(option);
            });
            dialectSelect.disabled = !countrySelect.value;
          };
          var draw = function () {
            var q = (searchInput.value || '').trim().toLowerCase();
            var gender = selectedGender();
            var preferredId = preferredVoiceForGender(gender);
            defaultVoiceId = preferredId;
            picks.textContent = '';
            if (!countrySelect.value || !dialectSelect.value) {
              if (note) note.textContent = language === 'ar' ? 'اختر الجنس، ثم الدولة واللهجة.' : 'Choose gender, then country and dialect.';
              return;
            }
            // Strict gender match: unknown/empty gender never appears for the opposite sex.
            var matched = voices.filter(function (voice) {
              if (voice._country !== countrySelect.value || voice._dialect !== dialectSelect.value) return false;
              if (normalizeGender(voice.gender) !== gender) return false;
              if (q && String(voice.name || '').toLowerCase().indexOf(q) === -1) return false;
              return true;
            });
            // Always surface the approved Hamsa voice for this gender when browsing Saudi dialects.
            var preferredVoice = voices.find(function (voice) { return voice.id === preferredId; });
            if (!preferredVoice) {
              preferredVoice = voices.find(function (voice) { return voice.id === approvedIdForGender(gender); });
              if (preferredVoice) preferredId = preferredVoice.id;
            }
            if (preferredVoice && !matched.some(function (voice) { return voice.id === preferredId; })) {
              if (!q || String(preferredVoice.name || '').toLowerCase().indexOf(q) !== -1) {
                matched.unshift(preferredVoice);
              }
            }
            // Prefer saved/approved Hamsa advertising voice for the selected gender at the top.
            matched.sort(function (a, b) {
              var aScore = a.id === preferredId ? 0 : (String(a.provider || '') === 'hamsa' ? 1 : 2);
              var bScore = b.id === preferredId ? 0 : (String(b.provider || '') === 'hamsa' ? 1 : 2);
              return aScore - bScore;
            });
            if (note) {
              note.textContent = language === 'ar'
                ? ('المعتمد لهذا الجنس: ' + (preferredVoice && preferredVoice.name ? preferredVoice.name : preferredId))
                : ('Approved for this gender: ' + (preferredVoice && preferredVoice.name ? preferredVoice.name : preferredId));
            }
            if (!matched.length) {
              if (note) note.textContent = language === 'ar'
                ? 'لا يوجد صوت بهذا الجنس في هذه اللهجة. لن نبدّل إلى الجنس الآخر تلقائياً.'
                : 'No voice for this gender in this dialect. The opposite gender will not be substituted.';
              return;
            }
            matched.forEach(function (voice) {
              var label = document.createElement(library.getAttribute('data-voice-choose') === '1' ? 'label' : 'button');
              label.type = library.getAttribute('data-voice-choose') === '1' ? '' : 'button';
              var input = document.createElement('input');
              input.type = library.getAttribute('data-voice-choose') === '1' ? 'radio' : 'hidden';
              input.name = 'voice';
              input.value = voice.id;
              input.setAttribute('data-voice-id', voice.id);
              input.setAttribute('data-voice-gender-value', normalizeGender(voice.gender) || gender);
              if (voice.id === preferredId) input.checked = true;
              var name = document.createElement('bdi');
              var labelText = voice.name || voice.id;
              if (voice.status === 'setup' && language === 'ar') labelText += ' — قيد التجهيز';
              else if (voice.status === 'setup') labelText += ' — setup';
              name.textContent = labelText;
              label.appendChild(input);
              label.appendChild(name);
              picks.appendChild(label);
              if (library.getAttribute('data-voice-choose') === '1') {
                input.addEventListener('change', function () {
                  if (!input.checked) return;
                  if (normalizeGender(voice.gender) !== selectedGender()) return;
                  persistVoicePref(selectedGender(), voice.id);
                });
              }
            });
            var chosen = picks.querySelector('input:checked');
            var preferred = picks.querySelector('input[value="' + preferredId + '"]');
            var firstVoice = picks.querySelector('input[name="voice"]');
            if (!chosen && preferred) preferred.checked = true;
            else if (!chosen && firstVoice) firstVoice.checked = true;
            var selectedInput = picks.querySelector('input:checked');
            var selected = matched.find(function (v) { return v.id === ((selectedInput || {}).value); });
            if (selected && selected.status === 'setup' && note) {
              note.textContent = language === 'ar'
                ? (String(selected.provider || '') === 'hamsa'
                  ? 'صوت همسة المعتمد يحتاج مفتاح API على الخادم — بدون تحويل تلقائي لجنس أو مزود آخر.'
                  : 'صوت ناما السعودي يحتاج خادم استدلال مخصّص — بدون تحويل تلقائي لمزود آخر.')
                : (String(selected.provider || '') === 'hamsa'
                  ? 'Approved Hamsa voice needs a server API key — no automatic gender or provider fallback.'
                  : 'NAMAA Saudi needs a dedicated inference host — no automatic fallback.');
            }
          };
          countrySelect.addEventListener('change', function () { fillDialects(); draw(); });
          dialectSelect.addEventListener('change', draw);
          searchInput.addEventListener('input', draw);
          genderInputs.forEach(function (input) {
            var refreshGender = function () {
              // Defer so the radio's checked state is committed before we read it.
              setTimeout(function () {
                var g = selectedGender();
                defaultVoiceId = preferredVoiceForGender(g);
                persistVoicePref(g, defaultVoiceId);
                draw();
              }, 0);
            };
            input.addEventListener('change', refreshGender);
            input.addEventListener('click', refreshGender);
          });
          if (countries.SA) {
            countrySelect.value = 'SA';
          }
          fillDialects();
          if (countrySelect.value === 'SA') {
            if ([].some.call(dialectSelect.options, function (o) { return o.value === 'saudi-najdi'; })) {
              dialectSelect.value = 'saudi-najdi';
            } else if (dialectSelect.options.length > 1) {
              dialectSelect.selectedIndex = 1;
            }
          }
          var bootPref = readStoredPref();
          if (bootPref.gender) applyGenderRadios(bootPref.gender);
          defaultVoiceId = preferredVoiceForGender(selectedGender());
          draw();
          // Prefer saved campaign preference over browser form restore / HTML male default.
          // Only force-restore from storage on boot/pageshow — never fight an in-progress user click.
          var bootSynced = false;
          var syncGenderDraw = function (force) {
            var stored = readStoredPref();
            if (force || !bootSynced) {
              if (stored.gender) applyGenderRadios(stored.gender);
              bootSynced = true;
            }
            defaultVoiceId = preferredVoiceForGender(selectedGender());
            draw();
          };
          setTimeout(function () { syncGenderDraw(true); }, 0);
          setTimeout(function () { syncGenderDraw(true); }, 120);
          window.addEventListener('pageshow', function () {
            bootSynced = false;
            syncGenderDraw(true);
          });
        });
      }).catch(function () {
        libraries.forEach(function (library) {
          var note = library.querySelector('[data-voice-note]');
          if (note) note.textContent = language === 'ar' ? 'تعذر تحميل كتالوج الأصوات.' : 'The voice catalog could not be loaded.';
        });
      });
    }

  document.querySelectorAll('form[data-video-upload]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (form.getAttribute('data-ready') === '1') return;
      var input = form.querySelector('input[type="file"]');
      var file = input && input.files ? input.files[0] : null;
      if (!file) return;
      event.preventDefault();
      var status = document.getElementById(form.getAttribute('data-status') || '');
      var button = form.querySelector('button[type="submit"]');
      if (status) {
        status.className = 'notice stage-status';
        status.textContent = dict[language].video_uploading;
      }
      if (button) button.disabled = true;
      form.setAttribute('data-ready', '1');
      form.submit();
    });
  });

    var videoSeconds = document.getElementById('video-seconds');
  document.querySelectorAll('[data-video-seconds]').forEach(function (select) {
    select.addEventListener('change', function () {
      if (videoSeconds && !select.options[select.selectedIndex].disabled) videoSeconds.value = select.value;
      document.querySelectorAll('[data-video-seconds]').forEach(function (other) {
        if (other !== select) other.value = select.value;
      });
    });
  });
  var videoGenerate = document.getElementById('videoGenerate');
  if (videoGenerate) {
    var videoStatus = document.getElementById('video-gen-status');
    var showVideoStatus = function (text, failed) {
      [videoStatus].concat(Array.prototype.slice.call(document.querySelectorAll('[data-video-status]'))).forEach(function (node) {
        if (!node) return;
        node.hidden = false;
        node.className = failed ? 'notice stage-status is-error' : 'notice stage-status';
        node.textContent = '';
        if (failed && text.indexOf('ترقية الباقة') !== -1) {
          var link = document.createElement('a');
          link.href = '/?pricing=1#pricing';
          link.textContent = text;
          node.appendChild(link);
        } else {
          node.textContent = text;
        }
      });
    };
    var setVideoBusy = function (busy, label) {
      document.querySelectorAll('[form="videoGenerate"], #videoGenerate button').forEach(function (node) {
        node.disabled = !!busy;
        if (node.tagName === 'BUTTON' && label) node.textContent = label;
      });
    };
    var videoStatusText = function (payload) {
      if (!payload) {
        return language === 'ar'
          ? 'فيديوك قيد التجهيز الآن. عادةً دقيقة إلى ثلاث دقائق — الصفحة تتحدّث تلقائياً.'
          : 'Your video is being prepared now. Usually 1–3 minutes — this page updates automatically.';
      }
      if (payload.error && (payload.status === 'failed' || payload.providers_busy)) return payload.error;
      if (payload.message) return payload.message;
      var label = payload.label || payload.status || '';
      if (payload.status === 'processing') {
        return language === 'ar'
          ? 'فيديوك قيد التجهيز الآن. عادةً دقيقة إلى ثلاث دقائق — يمكنك مغادرة الصفحة والعودة لاحقاً.'
          : 'Your video is being prepared now. Usually 1–3 minutes — you can leave and come back later.';
      }
      if (payload.status === 'queued') {
        return language === 'ar' ? 'جارٍ إرسال طلبك الآن… ثوانٍ معدودة ثم يبدأ التوليد.' : 'Sending your request now… generation starts in a few seconds.';
      }
      return label || (language === 'ar' ? 'جاري تجهيز الفيديو…' : 'Preparing your video…');
    };
    var watchVideo = function () {
      fetch('/app/ai/video-status.php?campaign_id=' + encodeURIComponent(videoGenerate.getAttribute('data-campaign') || ''), { credentials: 'same-origin' })
        .then(function (response) { return response.json(); })
        .then(function (payload) {
          if (!payload || payload.status === 'queued' || payload.status === 'processing') {
            showVideoStatus(videoStatusText(payload), false);
            setVideoBusy(true, language === 'ar' ? 'جاري تجهيز الفيديو…' : 'Preparing your video…');
            window.setTimeout(watchVideo, 5000);
            return;
          }
          if (payload.status === 'completed' || payload.status === 'failed') location.reload();
        })
        .catch(function () { window.setTimeout(watchVideo, 5000); });
    };
    videoGenerate.addEventListener('submit', function (event) {
      event.preventDefault();
      showVideoStatus(language === 'ar' ? 'جارٍ بدء التوليد… لن يُخصم رصيد إن فشل الإرسال.' : 'Starting generation… no credits charged if dispatch fails.', false);
      setVideoBusy(true, language === 'ar' ? 'جاري تجهيز الفيديو…' : 'Preparing your video…');
      fetch(videoGenerate.action, { method: 'POST', body: new FormData(videoGenerate), credentials: 'same-origin' })
        .then(function (response) {
          return response.text().then(function (text) {
            var payload = null;
            try { payload = text ? JSON.parse(text) : null; } catch (e) { payload = null; }
            return { http: response.status, okHttp: response.ok, payload: payload, text: text };
          });
        })
        .then(function (pack) {
          var payload = pack.payload;
          if (!payload) {
            showVideoStatus(language === 'ar' ? 'تعذر إنشاء الفيديو. حدّث الصفحة ثم حاول مرة أخرى.' : 'Could not create the video. Refresh and try again.', true);
            setVideoBusy(false, language === 'ar' ? 'إنشاء الفيديو' : 'Create video');
            // A long local render may have finished server-side even if the browser cut the response.
            window.setTimeout(function () { location.reload(); }, 1200);
            return;
          }
          if (!payload.ok) {
            showVideoStatus(payload.error || (language === 'ar' ? 'تعذر إنشاء الفيديو.' : 'The video could not be generated.'), true);
            setVideoBusy(false, language === 'ar' ? 'إنشاء الفيديو' : 'Create video');
            return;
          }
          showVideoStatus(videoStatusText(payload), false);
          if (payload.status === 'completed') {
            location.reload();
            return;
          }
          if (payload.status === 'processing' || payload.status === 'queued') {
            setVideoBusy(true, language === 'ar' ? 'جاري تجهيز الفيديو…' : 'Preparing your video…');
            watchVideo();
            return;
          }
          setVideoBusy(false, language === 'ar' ? 'إنشاء الفيديو' : 'Create video');
        })
        .catch(function () {
          showVideoStatus(language === 'ar' ? 'تعذر إنشاء الفيديو. حدّث الصفحة — قد يكون الفيديو اكتمل.' : 'Could not create the video. Refresh — it may already be ready.', true);
          setVideoBusy(false, language === 'ar' ? 'إنشاء الفيديو' : 'Create video');
          window.setTimeout(function () { location.reload(); }, 1200);
        });
    });
    if (videoGenerate.getAttribute('data-running') === '1') {
      setVideoBusy(true, language === 'ar' ? 'جاري تجهيز الفيديو…' : 'Preparing your video…');
      watchVideo();
    }
  }

  var variationForm = document.getElementById('variationForm');
  if (variationForm) {
    variationForm.onsubmit = async function (event) {
      event.preventDefault();
      var status = document.getElementById('variation-status');
      var button = document.getElementById('generate-variation');
      document.querySelectorAll('input[name="lang"]').forEach(function (node) {
        node.value = language;
      });
      button.disabled = true;
      status.className = 'notice';
      button.classList.add('is-busy');
      status.textContent = dict[language].generating_variation;
      try {
        var response = await fetch('/app/ai/variation.php', { method: 'POST', body: new FormData(variationForm) });
        var payload = await response.json();
        if (!response.ok) throw new Error(payload.error || 'Variation failed');
        location.href = payload.redirect;
      } catch (error) {
        status.className = 'notice is-error';
        status.textContent = error.message;
        button.disabled = false;
        button.classList.remove('is-busy');
      }
    };
  }

  var demoDialog = document.getElementById('demo-viewer');
  var demoStage = document.getElementById('demo-stage');

  function openDemo(node) {
    if (!demoDialog || !demoStage) return;
    var kind = node.getAttribute('data-kind');
    var src = node.getAttribute('data-src');
    if (!kind || !src) return;
    demoStage.replaceChildren();
    var media;
    if (kind === 'video') {
      media = document.createElement('video');
      media.controls = true;
      media.autoplay = true;
      media.playsInline = true;
    } else if (kind === 'audio') {
      media = document.createElement('audio');
      media.controls = true;
      media.autoplay = true;
    } else {
      media = document.createElement('img');
      media.alt = '';
    }
    media.src = src;
    demoStage.appendChild(media);
    if (kind !== 'image' && media.play) {
      var pending = media.play();
      if (pending && pending.catch) pending.catch(function () {});
    }
    if (typeof demoDialog.showModal === 'function') demoDialog.showModal();
    else demoDialog.setAttribute('open', '');
  }

  document.querySelectorAll('[data-kind]').forEach(function (node) {
    node.addEventListener('click', function () { openDemo(node); });
    node.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        openDemo(node);
      }
    });
  });
  if (demoDialog && demoStage) {
    demoDialog.addEventListener('close', function () { demoStage.replaceChildren(); });
    demoDialog.addEventListener('click', function (event) {
      if (event.target === demoDialog) demoDialog.close();
    });
  }

  var readingFlow = document.getElementById('reading-flow');
  if (readingFlow) {
    var readingRows = readingFlow.querySelectorAll('[data-state]');
    var readingIndex = 0;
    var readingButton = document.getElementById('reading-continue');
    function showReadingStep() {
      if (readingIndex >= readingRows.length) {
        if (readingButton) readingButton.click();
        return;
      }
      readingRows[readingIndex].classList.add('is-on');
      readingIndex += 1;
      window.setTimeout(showReadingStep, 420);
    }
    window.setTimeout(showReadingStep, 280);
  }

  var savedIdea = window.sessionStorage ? sessionStorage.getItem('rateb-idea') : '';
  var ideaBox = document.querySelector('#idea-form [name="idea"], #idea-form-modal [name="idea"]');
  if (savedIdea && ideaBox && !ideaBox.value) {
    ideaBox.value = savedIdea;
    sessionStorage.removeItem('rateb-idea');
  }
  function bindIdeaUploader(formId, filesId, picksId) {
    var ideaForm = document.getElementById(formId);
    var ideaFiles = document.getElementById(filesId);
    var ideaPicks = document.getElementById(picksId);
    if (!ideaForm || !ideaFiles || !ideaPicks) return;
    var picked = [];
    var imageTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    var videoTypes = ['video/mp4', 'video/webm'];
    function ideaNotice(key) {
      var old = ideaForm.querySelector('.idea-client-error');
      if (old) old.remove();
      var labels = dict[language] || dict.en;
      if (!labels[key]) return;
      var note = document.createElement('p');
      note.className = 'idea-error idea-client-error';
      note.textContent = labels[key];
      ideaForm.insertBefore(note, ideaForm.firstChild);
    }
    function renderPicks() {
      ideaPicks.replaceChildren();
      picked.forEach(function (file, index) {
        var item = document.createElement('figure');
        item.className = 'pick';
        var media;
        if (file.type.indexOf('image/') === 0) {
          media = document.createElement('img');
          media.alt = '';
        } else {
          media = document.createElement('video');
          media.muted = true;
          media.playsInline = true;
        }
        media.src = URL.createObjectURL(file);
        item.appendChild(media);
        var caption = document.createElement('figcaption');
        var sizeLabel = file.size >= 1048576
          ? (Math.round(file.size / 104857.6) / 10) + (language === 'ar' ? ' م.ب' : ' MB')
          : Math.max(1, Math.round(file.size / 1024)) + (language === 'ar' ? ' ك.ب' : ' KB');
        caption.textContent = file.name + ' · ' + sizeLabel;
        item.appendChild(caption);
        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'quiet';
        remove.textContent = (dict[language] && dict[language].remove_file) || 'Remove';
        remove.addEventListener('click', function () {
          URL.revokeObjectURL(media.src);
          picked.splice(index, 1);
          renderPicks();
        });
        item.appendChild(remove);
        ideaPicks.appendChild(item);
      });
    }
    ideaFiles.addEventListener('change', function () {
      var hasVideo = ideaForm.getAttribute('data-has-video') === '1' || picked.some(function (file) { return videoTypes.indexOf(file.type) >= 0; });
      Array.prototype.forEach.call(ideaFiles.files, function (file) {
        var image = imageTypes.indexOf(file.type) >= 0;
        var video = videoTypes.indexOf(file.type) >= 0;
        if (!image && !video) {
          ideaNotice('file_type');
          return;
        }
        if ((image && file.size > 8 * 1024 * 1024) || (video && file.size > 40 * 1024 * 1024)) {
          ideaNotice('file_size');
          return;
        }
        if (video && hasVideo) {
          ideaNotice('video_one');
          return;
        }
        if (video) hasVideo = true;
        picked.push(file);
      });
      ideaFiles.value = '';
      renderPicks();
    });
    ideaForm.addEventListener('submit', function (event) {
      if (ideaForm.getAttribute('data-guest') === '1') {
        event.preventDefault();
        var box = ideaForm.querySelector('[name="idea"]');
        if (box && window.sessionStorage) sessionStorage.setItem('rateb-idea', box.value);
        var opener = document.querySelector('[data-auth="register"]');
        if (opener) opener.click();
        return;
      }
      if (!window.FormData || !window.XMLHttpRequest) return;
      event.preventDefault();
      var data = new FormData(ideaForm);
      data.delete('files[]');
      picked.forEach(function (file) { data.append('files[]', file); });
      var bar = document.getElementById('upload-bar');
      var progress = document.getElementById('upload-progress');
      if (progress) progress.hidden = false;
      var xhr = new XMLHttpRequest();
      xhr.open('POST', ideaForm.action);
      xhr.upload.onprogress = function (e) {
        if (bar && e.lengthComputable) bar.style.width = Math.round((e.loaded / e.total) * 100) + '%';
      };
      xhr.onload = function () {
        var finalUrl = xhr.responseURL || '';
        if (finalUrl.indexOf('/campaign.php') !== -1 || finalUrl.indexOf('view=') !== -1) {
          window.location.href = finalUrl;
          return;
        }
        document.open();
        document.write(xhr.responseText);
        document.close();
      };
      xhr.onerror = function () {
        if (progress) progress.hidden = true;
        ideaNotice('save_failed');
      };
      xhr.send(data);
    });
  }
  bindIdeaUploader('idea-form', 'idea-files', 'idea-picks');
  bindIdeaUploader('idea-form-modal', 'idea-files-modal', 'idea-picks-modal');

  var accountModal = document.getElementById('account-modal');
  function openAccountModal() {
    if (!accountModal) return;
    if (typeof accountModal.showModal === 'function' && !accountModal.open) {
      accountModal.showModal();
    }
  }
  function closeAccountModal() {
    if (accountModal && accountModal.open) accountModal.close();
  }
  document.querySelectorAll('[data-account-open]').forEach(function (node) {
    node.addEventListener('click', function (event) {
      event.preventDefault();
      openAccountModal();
    });
  });
  if (accountModal) {
    var accountCloser = accountModal.querySelector('[data-account-close]');
    if (accountCloser) {
      accountCloser.addEventListener('click', closeAccountModal);
    }
    accountModal.addEventListener('click', function (event) {
      if (event.target === accountModal) closeAccountModal();
    });
    if (accountModal.getAttribute('data-account-autoopen') === '1') {
      openAccountModal();
    }
  }

  function bindStudioPopup(id, openAttr, closeAttr, autoAttr) {
    var modal = document.getElementById(id);
    if (!modal) return;
    function openModal() {
      if (typeof modal.showModal === 'function' && !modal.open) modal.showModal();
    }
    function closeModal() {
      if (modal.open) modal.close();
    }
    document.querySelectorAll('[' + openAttr + ']').forEach(function (node) {
      node.addEventListener('click', function (event) {
        event.preventDefault();
        openModal();
      });
    });
    document.querySelectorAll('[' + closeAttr + ']').forEach(function (node) {
      node.addEventListener('click', closeModal);
    });
    modal.addEventListener('click', function (event) {
      if (event.target === modal) closeModal();
    });
    if (modal.getAttribute(autoAttr) === '1') openModal();
  }
  bindStudioPopup('brand-modal', 'data-brand-open', 'data-brand-close', 'data-brand-autoopen');
  bindStudioPopup('campaign-modal', 'data-campaign-open', 'data-campaign-close', 'data-campaign-autoopen');
  document.querySelectorAll('[data-brand-color-for]').forEach(function (picker) {
    var target = document.getElementById(picker.getAttribute('data-brand-color-for') || '');
    if (!target) return;
    picker.addEventListener('input', function () { target.value = picker.value; });
    target.addEventListener('input', function () {
      if (/^#[0-9a-fA-F]{6}$/.test(target.value)) picker.value = target.value;
    });
  });

  var checkoutModal = document.getElementById('checkoutModal');
  var pricingModal = document.getElementById('pricingModal');
  function checkoutPackages() {
    if (!checkoutModal) return {};
    try {
      return JSON.parse(checkoutModal.getAttribute('data-packages') || '{}') || {};
    } catch (err) {
      return {};
    }
  }
  function fillCheckout(code, fallback) {
    if (!checkoutModal) return;
    var pkg = checkoutPackages()[code] || fallback || {};
    var title = document.getElementById('checkout-title');
    var price = document.getElementById('checkout-price');
    var credits = document.getElementById('checkout-credits');
    var pack = document.getElementById('checkout-package');
    var word = checkoutModal.getAttribute('data-credits-word') || 'credits';
    if (title) title.textContent = pkg.name || '';
    if (price) price.textContent = pkg.price || '0';
    if (credits) credits.textContent = String(pkg.credits != null ? pkg.credits : '0') + ' ' + word;
    if (pack) pack.value = code || '';
  }
  function openCheckoutModal(code, fallback) {
    if (!checkoutModal || !code) return;
    fillCheckout(code, fallback);
    if (pricingModal && pricingModal.open) pricingModal.close();
    if (typeof checkoutModal.showModal === 'function' && !checkoutModal.open) {
      checkoutModal.showModal();
    }
  }
  function closeCheckoutModal(backToPricing) {
    if (checkoutModal && checkoutModal.open) checkoutModal.close();
    if (backToPricing && pricingModal && typeof pricingModal.showModal === 'function') {
      pricingModal.showModal();
    }
  }
  document.querySelectorAll('[data-checkout-open]').forEach(function (btn) {
    btn.addEventListener('click', function (event) {
      event.preventDefault();
      openCheckoutModal(btn.getAttribute('data-package') || '', {
        name: btn.getAttribute('data-name') || '',
        price: btn.getAttribute('data-price') || '0',
        credits: btn.getAttribute('data-credits') || '0'
      });
    });
  });
  document.querySelectorAll('[data-checkout-close]').forEach(function (btn) {
    btn.addEventListener('click', function () { closeCheckoutModal(false); });
  });
  document.querySelectorAll('[data-checkout-back]').forEach(function (btn) {
    btn.addEventListener('click', function () { closeCheckoutModal(!!pricingModal); });
  });
  if (checkoutModal) {
    checkoutModal.addEventListener('click', function (event) {
      if (event.target === checkoutModal) closeCheckoutModal(false);
    });
    var autoCode = checkoutModal.getAttribute('data-checkout-autoopen') || '';
    if (autoCode) openCheckoutModal(autoCode);
  }

  var authModal = document.getElementById('auth-modal');
  function paintGoogle() {
    if (!authModal || !window.google || !google.accounts || !google.accounts.id) return;
    var clientId = authModal.getAttribute('data-google-client') || '';
    if (!clientId) return;
    var csrf = authModal.querySelector('input[name="csrf_token"]');
    google.accounts.id.initialize({
      client_id: clientId,
      callback: function (response) {
        var data = new FormData();
        data.append('csrf_token', csrf ? csrf.value : '');
        data.append('credential', response.credential || '');
        var nextField = authModal.querySelector('input[name="next"]');
        data.append('next', nextField ? nextField.value : '/dashboard');
        var error = authModal.querySelector('form:not([hidden]) [data-auth-error]');
        fetch('/app/auth/google.php', { method: 'POST', body: data, credentials: 'same-origin' })
          .then(function (res) { return res.json(); })
          .then(function (payload) {
            if (payload && payload.ok && payload.redirect) {
              window.location.href = payload.redirect;
              return;
            }
            var key = (payload && payload.error) || 'google_failed';
            if (error) {
              error.hidden = false;
              error.textContent = (dict[language] && dict[language][key]) || key;
            }
          })
          .catch(function () {
            if (error) {
              error.hidden = false;
              error.textContent = dict[language].google_failed || 'Google sign-in could not be completed.';
            }
          });
      }
    });
  }
  if (authModal && authModal.getAttribute('data-google-client')) {
    window.addEventListener('load', paintGoogle);
  }
  function showAuth(which) {
    if (!authModal) return;
    var loginForm = document.getElementById('auth-login');
    var registerForm = document.getElementById('auth-register');
    if (loginForm) loginForm.hidden = which !== 'login';
    if (registerForm) registerForm.hidden = which !== 'register';
    authModal.querySelectorAll('[data-auth-error]').forEach(function (node) {
      node.hidden = true;
      node.textContent = '';
    });
    if (typeof authModal.showModal === 'function' && !authModal.open) authModal.showModal();
    apply();
  }
  var authParams = new URLSearchParams(location.search);
  if (authModal && (authParams.get('auth') === 'login' || authParams.get('auth') === 'register')) {
    var requested = authParams.get('next') || '/dashboard';
    document.querySelectorAll('#auth-modal input[name="next"]').forEach(function (node) {
      node.value = requested;
    });
    showAuth(authParams.get('auth') === 'register' ? 'register' : 'login');
  }
  document.addEventListener('click', function (event) {
    var opener = event.target.closest('[data-auth]');
    if (opener) {
      event.preventDefault();
      var next = opener.getAttribute('data-next') || '/dashboard';
      document.querySelectorAll('#auth-modal input[name="next"]').forEach(function (node) {
        node.value = next;
      });
      showAuth(opener.getAttribute('data-auth'));
    }
  });
  if (authModal) {
    var closer = authModal.querySelector('[data-auth-close]');
    if (closer) closer.addEventListener('click', function () { authModal.close(); });
    authModal.addEventListener('click', function (event) {
      var provider = event.target.closest('[data-provider]');
      if (provider) {
        event.preventDefault();
        var form = provider.closest('form');
        var error = form ? form.querySelector('[data-auth-error]') : null;
        var kind = provider.getAttribute('data-provider');
        var clientId = authModal.getAttribute('data-google-client') || '';
        if (kind === 'github') {
          var githubNext = authModal.querySelector('input[name="next"]');
          window.location.href = '/app/auth/github.php?next=' + encodeURIComponent(githubNext ? githubNext.value : '/dashboard');
          return;
        }
        if (kind === 'google' && clientId && window.google && google.accounts) {
          paintGoogle();
          google.accounts.id.prompt();
          return;
        }
        if (error) {
          error.hidden = false;
          error.textContent = kind === 'google'
            ? (dict[language].google_failed || '')
            : (dict[language].provider_soon || '');
        }
        return;
      }
      if (event.target === authModal) authModal.close();
    });
    authModal.querySelectorAll('form').forEach(function (form) {
      form.addEventListener('submit', function (event) {
        event.preventDefault();
        var error = form.querySelector('[data-auth-error]');
        var button = form.querySelector('button[type="submit"]');
        if (button) button.disabled = true;
        fetch(form.action, {
          method: 'POST',
          body: new FormData(form),
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json' }
        }).then(function (response) {
          return response.json().then(function (payload) {
            return { payload: payload };
          });
        }).then(function (result) {
          if (result.payload && result.payload.ok && result.payload.redirect) {
            window.location.href = result.payload.redirect;
            return;
          }
          var key = (result.payload && result.payload.error) || 'invalid_login';
          if (error) {
            error.hidden = false;
            error.textContent = (dict[language] && dict[language][key]) || key;
          }
        }).catch(function () {
          if (error) {
            error.hidden = false;
            error.textContent = dict[language].invalid_login || 'Invalid email or password.';
          }
        }).finally(function () {
          if (button) button.disabled = false;
        });
      });
    });
  }

  function ratebRecalcCampaignPoints() {
    var box = document.querySelector('[data-campaign-points-total]');
    if (!box) return;
    var strategy = Number(box.getAttribute('data-price-strategy') || 5);
    var image = Number(box.getAttribute('data-price-image') || 10);
    var storyboard = Number(box.getAttribute('data-price-storyboard') || 20);
    var voiceMin = Number(box.getAttribute('data-price-voice-min') || 5);
    var video5 = Number(box.getAttribute('data-price-video-5s') || 30);
    var images = Math.max(0, Number(box.getAttribute('data-images') || 1));
    var videoSeconds = Math.max(0, Number(box.getAttribute('data-video-seconds') || 30));
    var durationSelect = document.querySelector('#videoGenerate [data-video-seconds], [data-video-seconds]');
    if (durationSelect && durationSelect.value) {
      videoSeconds = Math.max(0, Number(durationSelect.value) || videoSeconds);
      box.setAttribute('data-video-seconds', String(videoSeconds));
    }
    var voiceSeconds = videoSeconds;
    var voicePts = voiceMin * Math.max(1, Math.ceil(voiceSeconds / 60));
    var videoPts = video5 * Math.max(1, Math.ceil(videoSeconds / 5));
    var producePts = voicePts + storyboard + videoPts;
    var total = strategy
      + (images * image)
      + storyboard
      + voicePts
      + videoPts;
    var value = box.querySelector('[data-points-total-value]');
    if (value) value.textContent = String(total);
    else {
      box.innerHTML = (document.documentElement.lang === 'ar' || language === 'ar')
        ? ('إجمالي تقديري للنقاط: <strong data-points-total-value>' + total + '</strong> نقطة — المعاينة مجانية وتُخصم النقاط عند اعتماد الحملة فقط')
        : ('Estimated points total: <strong data-points-total-value>' + total + '</strong> pts — preview is free; points are deducted only when you approve the campaign');
    }
    var produceValue = document.querySelector('[data-produce-total-value]');
    if (produceValue) produceValue.textContent = String(producePts);
  }
  window.ratebRecalcCampaignPoints = ratebRecalcCampaignPoints;
  document.querySelectorAll('[data-video-seconds]').forEach(function (node) {
    node.addEventListener('change', ratebRecalcCampaignPoints);
  });
  ratebRecalcCampaignPoints();
})();
